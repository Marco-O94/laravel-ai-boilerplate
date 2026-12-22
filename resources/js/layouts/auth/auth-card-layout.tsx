import { Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Card, CardContent } from '@/components/ui/card';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthCardLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { name } = usePage().props;

    return (
        <main className="relative flex min-h-svh items-center justify-center bg-background p-4">
            <div
                aria-hidden="true"
                className="absolute inset-0 bg-[radial-gradient(var(--border)_1px,transparent_1px)] [mask-image:radial-gradient(ellipse_at_center,black,transparent_75%)] [background-size:22px_22px]"
            />

            <div className="relative w-full max-w-[440px] animate-in duration-200 fade-in-0 zoom-in-95 motion-reduce:animate-none">
                <Card className="shadow-xl">
                    <CardContent className="flex flex-col items-center px-8 pt-6 pb-4">
                        <Link
                            href={home()}
                            className="mb-6 flex flex-col items-center gap-3 font-semibold"
                        >
                            <AppLogoIcon className="h-16 w-auto fill-current text-primary" />
                            {name}
                        </Link>

                        <div className="mb-8 text-center">
                            <h1 className="mb-2 text-2xl font-bold tracking-tight">
                                {title}
                            </h1>
                            <p className="text-sm text-muted-foreground">
                                {description}
                            </p>
                        </div>

                        <div className="w-full">{children}</div>
                    </CardContent>
                </Card>
            </div>
        </main>
    );
}
