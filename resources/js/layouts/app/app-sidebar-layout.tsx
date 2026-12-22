import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { cn } from '@/lib/utils';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const { component } = usePage();
    // The settings share a menu, which stays in place.
    const section = component.startsWith('settings/') ? 'settings' : component;
    const [first] = useState(section);

    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <div
                    key={section}
                    className={cn(
                        'min-w-0',
                        section !== first && 'animate-in duration-200 fade-in',
                    )}
                >
                    {children}
                </div>
            </AppContent>
        </AppShell>
    );
}
