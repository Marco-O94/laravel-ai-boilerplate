import { Head, usePage } from '@inertiajs/react';

export default function Home() {
    const { name } = usePage().props;

    return (
        <>
            <Head title="Home" />

            <h1 className="text-4xl font-semibold tracking-tight text-balance">
                {name}
            </h1>
            <p className="mt-4 max-w-prose text-muted-foreground">
                This is the public home page. Edit it in{' '}
                <code>resources/js/pages/site/home.tsx</code>.
            </p>
        </>
    );
}
