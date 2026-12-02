<?php

namespace App\Support;

use App\Models\Barangay;
use App\Models\Certificate;

final class CertificateTenantAccess
{
    public static function types(?int $barangayId): array
    {
        $name = strtolower(trim((string) Barangay::find($barangayId)?->name));

        $types = match ($name) {
            'san jose', 'barangay san jose' => CertificateTemplates::types(),
            'sicsican', 'barangay sicsican' => ['Business Clearance', 'Barangay Certification', 'Sicsican Indigency', 'Sicsican Clearance'],
            default => CertificateTemplates::types(),
        };

        if ($barangayId) {
            $dbTypes = Certificate::query()
                ->where('barangay_id', $barangayId)
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name')
                ->filter(fn ($t) => is_string($t) && $t !== '')
                ->values()
                ->all();

            foreach ($dbTypes as $dbType) {
                if (! in_array($dbType, $types, true) && self::allowsTypeName($name, $dbType)) {
                    $types[] = $dbType;
                }
            }
        }

        if (config('record_verification.certificate_type_enabled', false) && !in_array('Certificate of No Derogatory Record', $types, true)) {
            $types[] = 'Certificate of No Derogatory Record';
        }
        return array_values(array_unique($types));
    }

    private static function allowsTypeName(string $normalizedBarangayName, string $type): bool
    {
        if (in_array($normalizedBarangayName, ['sicsican', 'barangay sicsican'], true)) {
            return in_array($type, ['Business Clearance', 'Barangay Certification', 'Sicsican Indigency', 'Sicsican Clearance'], true);
        }

        if ($type === 'Certificate of No Derogatory Record') {
            return (bool) config('record_verification.certificate_type_enabled', false);
        }

        // Authoritative active DB certificate records can be surfaced when the reviewed-PDF
        // issuance workflow supports them; do not bypass tenant restrictions.
        return CertificateTemplates::isPdfAvailable($type) || in_array($type, CertificateTemplates::allTypes(), true);
    }

    public static function allows(?int $barangayId, string $type): bool
    {
        $barangay = Barangay::find($barangayId);
        if (! $barangay) {
            return false;
        }

        $name = strtolower(trim($barangay->name));
        if (in_array($name, ['sicsican', 'barangay sicsican'], true)) {
            return in_array($type, ['Business Clearance', 'Barangay Certification', 'Sicsican Indigency', 'Sicsican Clearance'], true);
        }

        if ($type === 'Certificate of No Derogatory Record') {
            return (bool) config('record_verification.certificate_type_enabled', false);
        }
        // Preserve existing validation and reviewed-PDF types for other tenants.
        return ! in_array($type, ['Business Clearance', 'Barangay Certification', 'Sicsican Indigency', 'Sicsican Clearance'], true);
    }
}
