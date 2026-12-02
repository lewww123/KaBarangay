<?php

namespace App\Providers;

use App\Auth\CachedEloquentUserProvider;
use App\Mail\Transport\GmailApiTransport;
use App\Models\AnnouncementAttendance;
use App\Models\Certificate;
use App\Models\CertificateRequest;
use App\Models\CitizenCharterService;
use App\Models\CitizenCharterVersion;
use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\LuponHearing;
use App\Models\LuponSettlement;
use App\Models\OrgChartPosition;
use App\Models\User;
use App\Observers\RecordVerificationLuponObserver;
use App\Observers\ReferenceDataObserver;
use App\Observers\ResidentUpdateObserver;
use App\Observers\UserAuthCacheObserver;
use App\Support\LoginAttemptRecorder;
use App\Support\LoginIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('gmail', fn (array $config = []) => new GmailApiTransport(
            (string) config('services.gmail.client_id', ''),
            (string) config('services.gmail.client_secret', ''),
            (string) config('services.gmail.refresh_token', ''),
        ));

        $this->configureDefaults();
        $this->configureRateLimiters();
        $this->configureAdminQueryLogging();
        Model::preventLazyLoading(! $this->app->isProduction());

        Auth::provider('cached-eloquent', fn ($app, array $config) => new CachedEloquentUserProvider(
            $app['hash'],
            $config['model'],
        ));
        User::observe(UserAuthCacheObserver::class);
        CertificateRequest::observe(ResidentUpdateObserver::class);
        AnnouncementAttendance::observe(ResidentUpdateObserver::class);
        foreach ([Certificate::class, OrgChartPosition::class, CitizenCharterService::class, CitizenCharterVersion::class] as $referenceModel) {
            $referenceModel::observe(ReferenceDataObserver::class);
        }
        foreach ([LuponCase::class, LuponComplaint::class, LuponCaseParty::class, LuponHearing::class, LuponSettlement::class] as $recordVerificationModel) {
            $recordVerificationModel::observe(RecordVerificationLuponObserver::class);
        }

    }

    /**
     * Register the named limiters for the three login POST routes.
     *
     * Each limiter applies an identifier limit (5 per 10 minutes) and a
     * shared per-IP limit (20 per 10 minutes). The first limit that is
     * exceeded drives the rejection, so its response callback records the
     * rate-limited attempt before the controller runs.
     */
    protected function configureRateLimiters(): void
    {
        RateLimiter::for('login-staff', fn (Request $request) => $this->loginLimits(
            $request,
            'staff',
            LoginAttemptRecorder::ACTOR_STAFF,
            LoginAttemptRecorder::CHANNEL_STAFF,
            fn (Request $r) => $r->input('full_name'),
            fn (Request $r) => $r->integer('barangay_id') ?: null,
        ));

        RateLimiter::for('login-resident', fn (Request $request) => $this->loginLimits(
            $request,
            'resident',
            LoginAttemptRecorder::ACTOR_RESIDENT,
            LoginAttemptRecorder::CHANNEL_RESIDENT,
            fn (Request $r) => $r->input('identifier'),
            fn (Request $r) => null,
        ));

    }

    /**
     * Build the identifier and per-IP limits for one login channel.
     *
     * Empty/whitespace identifiers skip the identifier limit entirely so a
     * shared empty bucket is never created; the per-IP limit remains the
     * backstop, and the recorder still stores a null identifier_hash.
     *
     * @param  callable(Request): ?string  $identifier
     * @param  callable(Request): ?int  $barangayId
     * @return array<int, Limit>
     */
    protected function loginLimits(
        Request $request,
        string $channel,
        string $actorType,
        string $channelName,
        callable $identifier,
        callable $barangayId,
    ): array {
        $record = function (Request $request, array $headers) use ($actorType, $channelName, $identifier, $barangayId): RedirectResponse|JsonResponse {
            LoginAttemptRecorder::record(
                $actorType,
                $channelName,
                LoginAttemptRecorder::STATUS_RATE_LIMITED,
                identifier: $identifier($request),
                barangayId: $barangayId($request),
                ipAddress: LoginIdentifier::clientIp($request),
            );

            $message = 'Too many login attempts. Please wait before trying again.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 429);
            }

            return redirect()
                ->back()
                ->withErrors(['login' => $message])
                ->withInput();
        };

        $identifierAfter = $identifier($request);
        $limits = [];

        if (LoginIdentifier::fingerprint($identifierAfter) !== null) {
            $limits[] = Limit::perMinutes(10, 5)
                ->by(LoginIdentifier::identifierKey($channel, $identifierAfter))
                ->response($record);
        }

        $limits[] = Limit::perMinutes(10, 20)
            ->by(LoginIdentifier::ipKey($channel, LoginIdentifier::clientIp($request)))
            ->response($record);

        return $limits;
    }

    /** Log opt-in admin query timings without recording bound resident data. */
    private function configureAdminQueryLogging(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (! config('logging.admin_queries.enabled') || $query->time < (float) config('logging.admin_queries.min_duration_ms', 0)) {
                return;
            }
            $request = request();
            if (! $request->isMethod('GET') || ! $request->is('admin', 'admin/*')) {
                return;
            }
            $requestId = $request->attributes->get('admin_query_request_id');
            if (! $requestId) {
                $requestId = (string) Str::uuid();
                $request->attributes->set('admin_query_request_id', $requestId);
            }
            Log::channel('admin_queries')->info('admin_sql_query', [
                'sql' => $query->sql,
                'duration_ms' => $query->time,
                'path' => $request->path(),
                'inertia' => $request->header('X-Inertia') === 'true',
                'partial_data' => $request->header('X-Inertia-Partial-Data'),
                'request_id' => $requestId,
            ]);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
