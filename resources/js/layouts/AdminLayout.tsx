import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    BarChart3,
    Banknote,
    Building2,
    ClipboardList,
    FileBarChart,
    HandCoins,
    LayoutDashboard,
    Network,
    Phone,
    Settings,
    UserCog,
    Users,
    Wallet,
    type LucideIcon,
} from 'lucide-react';

import DeskLayout, { DeskNavGroup, DeskNavLink } from '@/layouts/DeskLayout';

type AdminPage =
    | 'overview'
    | 'residents'
    | 'qr-scanner'
    | 'announcement-approvals'
    | 'sectors'
    | 'sector-applications'
    | 'certificates'
    | 'staff'
    | 'population'
    | 'record-verification'
    | 'audit-log'
    | 'reports'
    | 'financial-disclosure-allocation'
    | 'financial-disclosure-collection'
    | 'financial-disclosure-disbursement'
    | 'financial-disclosure-status-reports'
    | 'org-chart'
    | 'emergency-numbers'
    | 'settings';

type AdminLayoutProps = {
    children: ReactNode;
    active: AdminPage;
};

const financialDisclosureLinks: {
    id: AdminPage;
    href: string;
    label: string;
    icon: LucideIcon;
}[] = [
    {
        id: 'financial-disclosure-allocation',
        href: '/admin/financial-disclosure/allocations',
        label: 'Allocation',
        icon: Wallet,
    },
    {
        id: 'financial-disclosure-collection',
        href: '/admin/financial-disclosure/collections',
        label: 'Collection',
        icon: HandCoins,
    },
    {
        id: 'financial-disclosure-disbursement',
        href: '/admin/financial-disclosure/disbursements',
        label: 'Disbursement',
        icon: Banknote,
    },
    {
        id: 'financial-disclosure-status-reports',
        href: '/admin/financial-disclosure/status-reports',
        label: 'Status & Reports',
        icon: BarChart3,
    },
];

export default function AdminLayout({ children, active }: AdminLayoutProps) {
    const { auth } = usePage<{
        auth?: {
            user?: { name?: string };
            activeBarangay?: { id: number; name: string } | null;
        };
    }>().props;

    const name = auth?.user?.name || 'Barangay Admin';

    return (
        <DeskLayout
            portalLabel="Admin Portal"
            user={{ name, role: 'Administrator' }}
            searchPlaceholder="Search residents or requests"
            nav={
                <>
                    <DeskNavGroup>
                        <DeskNavLink
                            href="/admin"
                            icon={LayoutDashboard}
                            label="Overview"
                            active={active === 'overview'}
                        />
                        <DeskNavLink
                            href="/admin/residents"
                            icon={Users}
                            label="Residents"
                            active={active === 'residents'}
                        />
                    </DeskNavGroup>

                    <DeskNavGroup label="Barangay Records">
                        <DeskNavLink
                            href="/admin/sectors"
                            icon={Building2}
                            label="Sectors"
                            active={active === 'sectors'}
                        />
                        <DeskNavLink
                            href="/admin/staff"
                            icon={UserCog}
                            label="Staff"
                            active={active === 'staff'}
                        />
                        <DeskNavLink
                            href="/admin/population"
                            icon={BarChart3}
                            label="Population"
                            active={active === 'population'}
                        />
                        <DeskNavLink
                            href="/admin/reports"
                            icon={FileBarChart}
                            label="Reports"
                            active={active === 'reports'}
                        />
                        <DeskNavLink
                            href="/admin/org-chart"
                            icon={Network}
                            label="Org Chart"
                            active={active === 'org-chart'}
                        />
                        <DeskNavLink
                            href="/admin/emergency-numbers"
                            icon={Phone}
                            label="Emergency Numbers"
                            active={active === 'emergency-numbers'}
                        />
                    </DeskNavGroup>

                    <DeskNavGroup label="Financial Disclosure">
                        {financialDisclosureLinks.map((item) => (
                            <DeskNavLink
                                key={item.id}
                                href={item.href}
                                icon={item.icon}
                                label={item.label}
                                active={active === item.id}
                            />
                        ))}
                    </DeskNavGroup>

                    <DeskNavGroup label="System">
                        <DeskNavLink
                            href="/admin/audit-log"
                            icon={ClipboardList}
                            label="Audit Log"
                            active={active === 'audit-log'}
                        />
                        <DeskNavLink
                            href="/admin/settings"
                            icon={Settings}
                            label="Settings"
                            active={active === 'settings'}
                        />
                    </DeskNavGroup>
                </>
            }
        >
            {children}
        </DeskLayout>
    );
}
