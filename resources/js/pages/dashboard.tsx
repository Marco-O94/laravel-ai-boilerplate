import { Head } from '@inertiajs/react';
import { dashboard } from '@/routes';

type Props = {
    users: { total: number; verified: number };
};

export default function Dashboard({ users }: Props) {
    return (
        <>
            <Head title="Dashboard" />

            <div className="space-y-8 p-4">
                <h1 className="text-xl font-semibold tracking-tight">
                    Dashboard
                </h1>

                <ul className="grid grid-cols-[repeat(auto-fill,minmax(14rem,1fr))] gap-4">
                    <li className="rounded-lg border p-4">
                        <h2 className="text-sm font-medium">Users</h2>
                        <p className="text-2xl font-semibold tabular-nums">
                            {users.total}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {users.verified} with a verified email
                        </p>
                    </li>
                </ul>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};
