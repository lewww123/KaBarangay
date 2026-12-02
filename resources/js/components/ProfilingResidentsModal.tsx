import { ProfileModalHeader, type ProfileCrumb } from './profile-navigation';

export type ProfilingResidentList = {
    indicator: string;
    label: string;
    ownerType: 'family' | 'household';
    ownerId: number;
    residents: Array<{
        id: number;
        resident_number: string;
        full_name: string;
        status: string;
    }>;
};

export default function ProfilingResidentsModal({
    payload,
    crumbs = [],
    onBack,
    onClose,
    onOpenResident,
}: {
    payload: ProfilingResidentList;
    crumbs?: ProfileCrumb[];
    onBack?: () => void;
    onClose: () => void;
    onOpenResident: (residentId: number) => void;
}) {
    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
            role="dialog"
            aria-modal="true"
        >
            <div className="border-line-soft bg-canvas max-h-[85vh] w-full max-w-2xl overflow-hidden rounded-xl border shadow-lg">
                <ProfileModalHeader
                    title={`${payload.label} Residents`}
                    description={`${payload.residents.length} resident${payload.residents.length === 1 ? '' : 's'} included in this count.`}
                    crumbs={crumbs}
                    onBack={onBack}
                    onClose={onClose}
                />
                <div className="scrollbar-slim max-h-[65vh] overflow-y-auto px-5 py-4">
                    {payload.residents.length === 0 ? (
                        <p className="text-ink-muted text-xs">
                            No residents are included in this count.
                        </p>
                    ) : (
                        <table className="w-full text-left text-xs">
                            <thead className="border-line-soft bg-canvas text-ink-muted border-b font-semibold">
                                <tr>
                                    <th className="px-3 py-2">Resident ID</th>
                                    <th className="px-3 py-2">Full Name</th>
                                    <th className="px-3 py-2">Status</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {payload.residents.map((resident) => (
                                    <tr key={resident.id}>
                                        <td className="px-3 py-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onOpenResident(resident.id)
                                                }
                                                className="text-brand hover:underline"
                                            >
                                                {resident.resident_number ||
                                                    resident.id}
                                            </button>
                                        </td>
                                        <td className="px-3 py-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onOpenResident(resident.id)
                                                }
                                                className="text-brand hover:underline"
                                            >
                                                {resident.full_name}
                                            </button>
                                        </td>
                                        <td className="px-3 py-2">
                                            {resident.status}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            </div>
        </div>
    );
}
