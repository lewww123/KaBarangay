<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Models\Disbursement;
use App\Models\Resident;
use App\Models\Supplier;
use App\Support\FinancialDisclosureScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinancialAssistanceController extends Controller
{
    public function searchResidents(Request $request): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json(['residents' => []]);
        }

        $residents = Resident::query()
            ->where('barangay_id', $barangayId)
            ->where(function ($query) use ($q) {
                $like = '%'.$q.'%';
                $query->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('middle_name', 'like', $like)
                    ->orWhereRaw("CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,'')) LIKE ?", [$like]);
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(20)
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'household_number', 'sector_membership', 'purok'])
            ->map(fn (Resident $r) => [
                'id' => $r->id,
                'name' => trim(implode(' ', array_filter([$r->first_name, $r->middle_name, $r->last_name, $r->suffix]))),
                'resident_number' => $r->household_number,
                'sector' => $r->sector_membership,
                'purok' => $r->purok,
            ]);

        return response()->json(['residents' => $residents]);
    }

    public function beneficiaryHistory(Request $request, int $resident): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $residentModel = Resident::query()->where('barangay_id', $barangayId)->whereKey($resident)->firstOrFail();

        $assistances = Disbursement::query()
            ->where('beneficiary_resident_id', $resident)
            ->where('is_financial_assistance', true)
            ->with(['allocation:id,name,fiscal_year', 'supplier:id,name'])
            ->orderByDesc('disbursement_date')
            ->get()
            ->map(fn (Disbursement $d) => [
                'id' => $d->id,
                'disbursement_date' => $d->disbursement_date?->format('Y-m-d'),
                'assistance_type' => $d->assistance_type,
                'amount' => round((float) $d->amount, 2),
                'status' => $d->status,
                'allocation_name' => $d->allocation?->name,
                'fiscal_year' => $d->allocation?->fiscal_year,
                'supplier_name' => $d->supplier?->name,
                'payee' => $d->payee,
            ]);

        $totalReleased = $assistances->where('status', 'Released')->sum('amount');
        $totalApproved = $assistances->where('status', 'Approved')->sum('amount');
        $totalPending = $assistances->where('status', 'Draft')->sum('amount');

        return response()->json([
            'resident' => [
                'id' => $residentModel->id,
                'name' => trim(implode(' ', array_filter([$residentModel->first_name, $residentModel->middle_name, $residentModel->last_name, $residentModel->suffix]))),
                'sector' => $residentModel->sector_membership,
                'purok' => $residentModel->purok,
            ],
            'assistances' => $assistances->values()->all(),
            'totals' => [
                'released' => round((float) $totalReleased, 2),
                'approved_pending_release' => round((float) $totalApproved, 2),
                'draft' => round((float) $totalPending, 2),
            ],
        ]);
    }

    public function report(Request $request, string $type)
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());

        return match ($type) {
            'master-list' => $this->masterListReport($barangayId),
            'summary-type' => $this->summaryByTypeReport($barangayId),
            'summary-sector' => $this->summaryBySectorReport($barangayId),
            'beneficiary-history' => $this->beneficiaryHistoryReport($request, $barangayId),
            'monthly' => $this->monthlyReport($request, $barangayId),
            'supplier-master-list' => $this->supplierMasterListReport($barangayId),
            'supplier-transactions' => $this->supplierTransactionsReport($request, $barangayId),
            default => abort(404),
        };
    }

    private function masterListReport(int $barangayId): StreamedResponse
    {
        $rows = Disbursement::query()
            ->where('is_financial_assistance', true)
            ->whereIn('allocation_id', FinancialDisclosureScope::allocations($barangayId)->select('id'))
            ->with(['allocation:id,name,fiscal_year', 'beneficiaryResident:id,first_name,middle_name,last_name,suffix,sector_membership', 'supplier:id,name'])
            ->orderByDesc('disbursement_date')
            ->get();

        return $this->csv('financial-assistance-master-list.csv', [
            'Date', 'DV Number', 'Beneficiary', 'Sector', 'Assistance Type', 'Allocation', 'FY', 'Supplier', 'Payee', 'Amount', 'Status',
        ], $rows->map(fn (Disbursement $d) => [
            $d->disbursement_date?->format('Y-m-d'),
            $d->dv_number,
            $this->residentName($d->beneficiaryResident),
            $d->beneficiary_sector,
            $d->assistance_type,
            $d->allocation?->name,
            $d->allocation?->fiscal_year,
            $d->supplier?->name,
            $d->payee,
            number_format((float) $d->amount, 2, '.', ''),
            $d->status,
        ]));
    }

    private function summaryByTypeReport(int $barangayId): StreamedResponse
    {
        $rows = Disbursement::query()
            ->whereIn('allocation_id', FinancialDisclosureScope::allocations($barangayId)->select('id'))
            ->where('is_financial_assistance', true)
            ->whereNull('reversed_at')
            ->selectRaw("COALESCE(NULLIF(assistance_type,''), 'Unspecified') as assistance_type")
            ->selectRaw("COUNT(*) as transactions")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'Released' THEN amount ELSE 0 END),0) as released_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'Approved' THEN amount ELSE 0 END),0) as approved_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'Draft' THEN amount ELSE 0 END),0) as draft_amount")
            ->groupBy('assistance_type')
            ->orderBy('assistance_type')
            ->get();

        return $this->csv('financial-assistance-summary-by-type.csv', [
            'Assistance Type', 'Transactions', 'Released Amount', 'Approved Amount', 'Draft Amount',
        ], $rows->map(fn ($r) => [
            $r->assistance_type,
            $r->transactions,
            number_format((float) $r->released_amount, 2, '.', ''),
            number_format((float) $r->approved_amount, 2, '.', ''),
            number_format((float) $r->draft_amount, 2, '.', ''),
        ]));
    }

    private function summaryBySectorReport(int $barangayId): StreamedResponse
    {
        $rows = Disbursement::query()
            ->whereIn('allocation_id', FinancialDisclosureScope::allocations($barangayId)->select('id'))
            ->where('is_financial_assistance', true)
            ->whereNull('reversed_at')
            ->selectRaw("COALESCE(NULLIF(beneficiary_sector,''), 'Unspecified') as beneficiary_sector")
            ->selectRaw("COUNT(DISTINCT beneficiary_resident_id) as beneficiaries")
            ->selectRaw("COUNT(*) as transactions")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'Released' THEN amount ELSE 0 END),0) as released_amount")
            ->groupBy('beneficiary_sector')
            ->orderBy('beneficiary_sector')
            ->get();

        return $this->csv('financial-assistance-summary-by-sector.csv', [
            'Sector', 'Beneficiaries', 'Transactions', 'Released Amount',
        ], $rows->map(fn ($r) => [
            $r->beneficiary_sector,
            $r->beneficiaries,
            $r->transactions,
            number_format((float) $r->released_amount, 2, '.', ''),
        ]));
    }

    private function beneficiaryHistoryReport(Request $request, int $barangayId): StreamedResponse
    {
        $residentId = $request->integer('resident_id');
        $query = Disbursement::query()
            ->whereIn('allocation_id', FinancialDisclosureScope::allocations($barangayId)->select('id'))
            ->where('is_financial_assistance', true)
            ->with(['allocation:id,name,fiscal_year', 'beneficiaryResident:id,first_name,middle_name,last_name,suffix', 'supplier:id,name'])
            ->orderByDesc('disbursement_date');

        if ($residentId > 0) {
            $query->where('beneficiary_resident_id', $residentId);
        }

        $rows = $query->get();

        return $this->csv('financial-assistance-beneficiary-history.csv', [
            'Beneficiary', 'Date', 'Assistance Type', 'Allocation', 'FY', 'Supplier', 'Amount', 'Status',
        ], $rows->map(fn (Disbursement $d) => [
            $this->residentName($d->beneficiaryResident),
            $d->disbursement_date?->format('Y-m-d'),
            $d->assistance_type,
            $d->allocation?->name,
            $d->allocation?->fiscal_year,
            $d->supplier?->name,
            number_format((float) $d->amount, 2, '.', ''),
            $d->status,
        ]));
    }

    private function monthlyReport(Request $request, int $barangayId): StreamedResponse
    {
        $year = $request->integer('year') ?: (int) now()->year;
        $rows = Disbursement::query()
            ->whereIn('allocation_id', FinancialDisclosureScope::allocations($barangayId)->select('id'))
            ->where('is_financial_assistance', true)
            ->whereNull('reversed_at')
            ->whereYear('disbursement_date', $year)
            ->get(['disbursement_date', 'beneficiary_resident_id', 'status', 'amount']);

        $grouped = $rows->groupBy(fn ($d) => $d->disbursement_date?->format('Y-m'))->sortKeys();
        $csvRows = $grouped->map(function ($items, $month) {
            return [
                $month,
                $items->count(),
                $items->pluck('beneficiary_resident_id')->filter()->unique()->count(),
                number_format((float) $items->where('status', 'Released')->sum('amount'), 2, '.', ''),
            ];
        })->values();

        return $this->csv("financial-assistance-monthly-{$year}.csv", [
            'Month', 'Transactions', 'Beneficiaries', 'Released Amount',
        ], $csvRows);
    }

    private function supplierMasterListReport(int $barangayId): StreamedResponse
    {
        $rows = Supplier::query()
            ->where('barangay_id', $barangayId)
            ->withCount(['disbursements as linked_transactions_count'])
            ->withSum(['disbursements as actual_payments_sum' => fn ($q) => $q->where('status', 'Released')->whereNull('reversed_at')], 'amount')
            ->orderBy('name')
            ->get();

        return $this->csv('supplier-master-list.csv', [
            'Name', 'Category', 'Contact Person', 'Contact Number', 'Email', 'TIN/Registration', 'Status', 'Linked Transactions', 'Actual Payments',
        ], $rows->map(fn (Supplier $s) => [
            $s->name,
            $s->category,
            $s->contact_person,
            $s->contact_number,
            $s->email,
            $s->tin_registration,
            $s->status,
            $s->linked_transactions_count,
            number_format((float) ($s->actual_payments_sum ?? 0), 2, '.', ''),
        ]));
    }

    private function supplierTransactionsReport(Request $request, int $barangayId): StreamedResponse
    {
        $supplierId = (string) $request->query('supplier_id', '');
        $query = Disbursement::query()
            ->whereIn('allocation_id', FinancialDisclosureScope::allocations($barangayId)->select('id'))
            ->whereNotNull('supplier_id')
            ->with(['supplier:id,name', 'allocation:id,name,fiscal_year', 'beneficiaryResident:id,first_name,middle_name,last_name,suffix'])
            ->orderByDesc('disbursement_date');

        if ($supplierId !== '') {
            $query->where('supplier_id', $supplierId);
        }

        $rows = $query->get();

        return $this->csv('supplier-transactions.csv', [
            'Supplier', 'Date', 'DV Number', 'Payee', 'Beneficiary', 'Allocation', 'FY', 'Amount', 'Status', 'Assistance',
        ], $rows->map(fn (Disbursement $d) => [
            $d->supplier?->name,
            $d->disbursement_date?->format('Y-m-d'),
            $d->dv_number,
            $d->payee,
            $this->residentName($d->beneficiaryResident),
            $d->allocation?->name,
            $d->allocation?->fiscal_year,
            number_format((float) $d->amount, 2, '.', ''),
            $d->status,
            $d->is_financial_assistance ? 'Yes' : 'No',
        ]));
    }

    private function residentName($resident): ?string
    {
        if (! $resident) {
            return null;
        }

        return trim(implode(' ', array_filter([$resident->first_name, $resident->middle_name, $resident->last_name, $resident->suffix])));
    }

    private function csv(string $filename, array $headers, $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, is_array($row) ? $row : $row->all());
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
