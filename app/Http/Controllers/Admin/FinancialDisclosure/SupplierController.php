<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureFilters;
use App\Support\FinancialDisclosureScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SupplierController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $search = FinancialDisclosureFilters::string($request->query('search'));
        $status = FinancialDisclosureFilters::allowed($request->query('status'), ['Active', 'Inactive']);
        $category = FinancialDisclosureFilters::string($request->query('category'));

        $query = Supplier::query()
            ->where('barangay_id', $barangayId)
            ->withCount([
                'disbursements as linked_transactions_count',
                'disbursements as released_transactions_count' => fn ($q) => $q->where('status', 'Released')->whereNull('reversed_at'),
            ])
            ->withSum([
                'disbursements as actual_payments_sum' => fn ($q) => $q->where('status', 'Released')->whereNull('reversed_at'),
            ], 'amount');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where('name', 'like', $like)
                    ->orWhere('category', 'like', $like)
                    ->orWhere('contact_person', 'like', $like)
                    ->orWhere('contact_number', 'like', $like);
            });
        }
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($category !== '') {
            $query->where('category', $category);
        }

        $suppliers = $query->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Supplier $s) => $this->transform($s));

        $summary = [
            'total' => Supplier::query()->where('barangay_id', $barangayId)->count(),
            'active' => Supplier::query()->where('barangay_id', $barangayId)->where('status', 'Active')->count(),
        ];

        return response()->json(['suppliers' => $suppliers, 'summary' => $summary]);
    }

    public function store(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $validated = $this->validateSupplier($request);

        $duplicate = Supplier::query()
            ->where('barangay_id', $barangayId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->when($validated['contact_number'] ?? null, fn ($q, $num) => $q->where('contact_number', $num))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'A supplier with the same name and contact number already exists.']);
        }

        $supplier = Supplier::create([
            ...$validated,
            'barangay_id' => $barangayId,
            'created_by' => $actorId,
        ]);

        FinancialDisclosureAudit::record($request, $barangayId, $actorId, 'supplier_created', 'supplier', $supplier->name, entityUuid: $supplier->id, newStatus: $supplier->status);

        return back()->with('success', 'Supplier created successfully.');
    }

    public function show(Request $request, string $supplier): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $record = Supplier::query()->where('barangay_id', $barangayId)->whereKey($supplier)->firstOrFail();

        $transactions = $record->disbursements()
            ->with(['allocation:id,name,fiscal_year,category', 'beneficiaryResident:id,first_name,middle_name,last_name,suffix'])
            ->orderByDesc('disbursement_date')
            ->limit(100)
            ->get()
            ->map(fn ($d) => [
                'id' => $d->id,
                'disbursement_date' => $d->disbursement_date?->format('Y-m-d'),
                'payee' => $d->payee,
                'purpose' => $d->purpose,
                'amount' => round((float) $d->amount, 2),
                'status' => $d->status,
                'dv_number' => $d->dv_number,
                'is_financial_assistance' => (bool) $d->is_financial_assistance,
                'assistance_type' => $d->assistance_type,
                'beneficiary' => $d->beneficiaryResident ? trim(implode(' ', array_filter([$d->beneficiaryResident->first_name, $d->beneficiaryResident->middle_name, $d->beneficiaryResident->last_name, $d->beneficiaryResident->suffix]))) : null,
                'allocation' => $d->allocation?->name,
                'fiscal_year' => $d->allocation?->fiscal_year,
                'reversed_at' => $d->reversed_at?->toDateTimeString(),
            ]);

        $actualPayments = (float) $record->disbursements()->where('status', 'Released')->whereNull('reversed_at')->sum('amount');

        return response()->json([
            'supplier' => $this->transform($record),
            'actual_payments' => round($actualPayments, 2),
            'transactions' => $transactions,
        ]);
    }

    public function update(Request $request, string $supplier): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = Supplier::query()->where('barangay_id', $barangayId)->whereKey($supplier)->firstOrFail();
        $validated = $this->validateSupplier($request);

        $duplicate = Supplier::query()
            ->where('barangay_id', $barangayId)
            ->whereKeyNot($record->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->when($validated['contact_number'] ?? null, fn ($q, $num) => $q->where('contact_number', $num))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'A supplier with the same name and contact number already exists.']);
        }

        $record->update($validated);
        FinancialDisclosureAudit::record($request, $barangayId, $actorId, 'supplier_updated', 'supplier', $record->name, entityUuid: $record->id, newStatus: $record->status);

        return back()->with('success', 'Supplier updated successfully.');
    }

    private function validateSupplier(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'email' => ['nullable', 'email', 'max:255'],
            'tin_registration' => ['nullable', 'string', 'max:100'],
            'status' => ['required', 'in:Active,Inactive'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function transform(Supplier $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'category' => $s->category,
            'contact_person' => $s->contact_person,
            'contact_number' => $s->contact_number,
            'address' => $s->address,
            'email' => $s->email,
            'tin_registration' => $s->tin_registration,
            'status' => $s->status,
            'notes' => $s->notes,
            'linked_transactions_count' => (int) ($s->linked_transactions_count ?? $s->disbursements()->count()),
            'actual_payments' => round((float) ($s->actual_payments_sum ?? 0), 2),
        ];
    }
}
