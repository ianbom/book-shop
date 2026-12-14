// Components
import { Form, Head } from '@inertiajs/react';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({
    status,
    email,
    mustChangePassword,
}: {
    status?: string;
    email: string;
    mustChangePassword: boolean;
}) {
    return (
        <>
            <Head title="Verifikasi email" />

            <p className="text-foreground text-center text-sm font-medium break-all">
                {email}
            </p>

            {mustChangePassword && (
                <p className="text-muted-foreground text-center text-sm">
                    Setelah memverifikasi email, ganti kata sandi awal untuk
                    membuka Pesanan Saya.
                </p>
            )}

            {status === 'verification-link-sent' && (
                <div
                    className="text-success mb-4 text-center text-sm font-medium"
                    role="status"
                >
                    Tautan verifikasi baru telah dikirim ke alamat email Anda.
                </div>
            )}

            <Form {...send.form()} className="space-y-6 text-center">
                {({ processing }) => (
                    <>
                        <Button disabled={processing} variant="secondary">
                            {processing && <Spinner />}
                            Kirim ulang email verifikasi
                        </Button>

                        <TextLink
                            href={logout()}
                            className="mx-auto block text-sm"
                        >
                            Keluar
                        </TextLink>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    title: 'Verifikasi email',
    description:
        'Buka tautan verifikasi yang dikirim ke alamat email di bawah ini.',
};
