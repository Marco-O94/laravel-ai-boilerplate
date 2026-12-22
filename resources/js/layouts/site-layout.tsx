import { Link, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Button } from '@/components/ui/button';
import { dashboard, home, login, register } from '@/routes';
import { edit as profile } from '@/routes/profile';

export default function SiteLayout({ children }: PropsWithChildren) {
    const { auth, name } = usePage().props;

    return (
        <div className="flex min-h-svh flex-col bg-background text-foreground">
            <header className="border-b">
                <nav
                    aria-label="Main"
                    className="mx-auto flex h-16 max-w-5xl items-center justify-between gap-4 px-4"
                >
                    <Link
                        href={home()}
                        className="flex min-w-0 items-center gap-2 font-semibold"
                    >
                        <AppLogoIcon className="size-6 shrink-0 fill-current text-primary" />
                        <span className="truncate">{name}</span>
                    </Link>

                    <div className="flex shrink-0 items-center gap-2">
                        {!auth.user ? (
                            <>
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href={login()}>Log in</Link>
                                </Button>
                                <Button size="sm" asChild>
                                    <Link href={register()}>Sign up</Link>
                                </Button>
                            </>
                        ) : auth.user.is_admin ? (
                            <Button size="sm" asChild>
                                <Link href={dashboard()}>Admin panel</Link>
                            </Button>
                        ) : (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={profile()}>Account</Link>
                            </Button>
                        )}
                    </div>
                </nav>
            </header>

            <main className="mx-auto w-full max-w-5xl flex-1 px-4 py-16">
                {children}
            </main>

            <footer className="border-t">
                <p className="mx-auto max-w-5xl px-4 py-6 text-sm text-muted-foreground">
                    © {new Date().getFullYear()} {name}
                </p>
            </footer>
        </div>
    );
}
