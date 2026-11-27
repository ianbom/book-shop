import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { LockKeyhole } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { exactRupiah as rupiah } from '@/lib/format';

export type Settlement = {
    archived: boolean;
    locked: boolean;
    summary: {
        subtotal: string;
        historical_dp: string;
        historical_paid: string;
        wallet_paid: string;
        outstanding_books: string;
        shipping_cost: string;
        total: string;
        outstanding: string;
        weight: number;
        shipping_selected: boolean;
        books_paid: boolean;
    };
};
export type SettlementAddress = {
    id: number;
    label: string;
    destination_contact_name: string;
    destination_contact_phone: string | null;
    destination_address: string;
    destination_postal_code: string;
};
type Rate = {
    courier_company: string;
    courier_type: string;
    courier_service_name: string;
    price: string;
    duration: string | null;
};

export default function OrderSettlement({
    orderId,
    settlement,
    admin = false,
    addresses = [],
    balance = '0.00',
}: {
    orderId: number;
    settlement: Settlement;
    admin?: boolean;
    addresses?: SettlementAddress[];
    balance?: string;
}) {
    const summary = settlement.summary;
    return (
        <div
            data-order-settlement={admin ? 'admin' : undefined}
            className={
                admin
                    ? 'bg-card space-y-5 rounded-xl border p-4 sm:p-5'
                    : 'mt-4 space-y-5'
            }
        >
            {!admin && settlement.archived && (
                <p className="text-muted-foreground text-sm">
                    Arsip historis. Pembayaran dan pengiriman tidak dapat
                    diubah.
                </p>
            )}
            {admin && (
                <>
                    <div className="order-detail-import-notice">
                        <LockKeyhole
                            className="order-detail-desktop"
                            aria-hidden="true"
                        />
                        <h2 className="order-detail-settlement-title font-heading text-lg font-bold">
                            Pesanan import · Pelunasan saldo
                        </h2>
                        <span className="order-detail-desktop">
                            {settlement.archived
                                ? 'Pesanan impor · Arsip historis'
                                : 'Pesanan impor · Pelunasan saldo'}
                        </span>
                        <p className="text-muted-foreground text-sm">
                            {settlement.archived
                                ? 'Arsip historis. Tidak menerima pembayaran atau perubahan pengiriman.'
                                : 'DP hanya informasi, bukan pengurang tagihan. Pelanggan melunasi sisa tagihan dengan saldo wallet.'}
                        </p>
                    </div>
                    <dl className="grid gap-2 text-sm">
                        {[
                            ['Total net buku', rupiah(summary.subtotal)],
                            [
                                'DP historis (informasi)',
                                rupiah(summary.historical_dp),
                            ],
                            [
                                'Sudah dibayar historis',
                                rupiah(summary.historical_paid),
                            ],
                            [
                                'Dibayar dengan saldo',
                                rupiah(summary.wallet_paid),
                            ],
                            ['Sisa buku', rupiah(summary.outstanding_books)],
                            ['Berat total', `${summary.weight} gram`],
                            [
                                'Ongkos kirim',
                                summary.shipping_selected
                                    ? rupiah(summary.shipping_cost)
                                    : settlement.archived
                                      ? 'Historis tidak tersedia'
                                      : 'Belum dipilih',
                            ],
                            [
                                'Sisa pelunasan',
                                `${rupiah(summary.outstanding)}${summary.shipping_selected ? '' : ' (belum termasuk ongkir)'}`,
                            ],
                        ].map(([label, value]) => (
                            <div
                                key={label}
                                data-summary-field={label}
                                className="flex flex-wrap justify-between gap-x-4 gap-y-1"
                            >
                                <dt>{label}</dt>
                                <dd className="font-semibold">
                                    {label === 'Sisa pelunasan' ? (
                                        <>
                                            {rupiah(summary.outstanding)}
                                            {!summary.shipping_selected && (
                                                <span className="order-detail-shipping-note">
                                                    {' '}
                                                    (belum termasuk ongkir)
                                                </span>
                                            )}
                                        </>
                                    ) : (
                                        value
                                    )}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </>
            )}
            {!admin && !settlement.locked && (
                <CustomerSettlement
                    orderId={orderId}
                    summary={summary}
                    addresses={addresses}
                    balance={balance}
                />
            )}
        </div>
    );
}

function CustomerSettlement({
    orderId,
    summary,
    addresses,
    balance,
}: {
    orderId: number;
    summary: Settlement['summary'];
    addresses: SettlementAddress[];
    balance: string;
}) {
    const base = `/customer/dashboard/orders/${orderId}/settlement`;
    const [changingShipping, setChangingShipping] = useState(false);
    const [addressId, setAddressId] = useState('');
    const [rates, setRates] = useState<Rate[]>([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const shipping = useForm({
        address_id: '',
        courier_company: '',
        courier_type: '',
        shipping_cost: '',
    });
    const payment = useForm({ amount: summary.outstanding });
    const enoughBalance =
        BigInt(balance.replace('.', '')) >=
        BigInt(summary.outstanding.replace('.', ''));
    async function getRates() {
        setLoading(true);
        setError('');
        setRates([]);
        try {
            const response = await fetch(
                `${base}/rates?address_id=${encodeURIComponent(addressId)}`,
                { headers: { Accept: 'application/json' } },
            );
            const result = await response.json();
            if (!response.ok)
                throw new Error(
                    Object.values(result.errors ?? {})
                        .flat()
                        .join(' ') ||
                        result.message ||
                        'Tarif tidak tersedia. Periksa alamat lalu coba lagi.',
                );
            setRates(result.rates);
            if (!result.rates.length)
                setError('Tidak ada layanan pengiriman untuk alamat ini.');
        } catch (cause) {
            setError(
                cause instanceof Error
                    ? cause.message
                    : 'Tarif gagal dimuat. Coba lagi.',
            );
        } finally {
            setLoading(false);
        }
    }
    function selectRate(rate: Rate) {
        shipping.transform(() => ({
            address_id: addressId,
            courier_company: rate.courier_company,
            courier_type: rate.courier_type,
            shipping_cost: rate.price,
        }));
        shipping.post(`${base}/shipping`, {
            preserveScroll: true,
            onSuccess: () => {
                setRates([]);
                setChangingShipping(false);
                payment.clearErrors();
            },
        });
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        payment.transform((data) => ({ ...data, amount: summary.outstanding }));
        payment.post(`${base}/payment`, {
            preserveScroll: true,
        });
    }
    return (
        <div className="space-y-4 border-t pt-4">
            {(!summary.shipping_selected || changingShipping) && (
                <div className="grid gap-2">
                    <p className="text-sm">
                        Pilih alamat dan layanan pengiriman untuk menghitung
                        tagihan.
                    </p>
                    {changingShipping && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={shipping.processing}
                            onClick={() => setChangingShipping(false)}
                        >
                            Batal ubah pengiriman
                        </Button>
                    )}
                    <Label htmlFor="settlement-address">Alamat tujuan</Label>
                    <select
                        id="settlement-address"
                        className="bg-background min-h-10 w-full min-w-0 rounded-md border px-3"
                        value={addressId}
                        onChange={(event) => {
                            setAddressId(event.target.value);
                            setRates([]);
                            setError('');
                        }}
                        disabled={
                            loading || shipping.processing || payment.processing
                        }
                    >
                        <option value="">Pilih alamat</option>
                        {addresses.map((address) => (
                            <option key={address.id} value={address.id}>
                                {address.label} ·{' '}
                                {address.destination_contact_name} ·{' '}
                                {address.destination_address}{' '}
                                {address.destination_postal_code}
                            </option>
                        ))}
                    </select>
                    <Link
                        className="text-primary text-sm underline"
                        href="/customer/dashboard/profile"
                    >
                        Tambah / lengkapi alamat dan nomor telepon
                    </Link>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={
                            !addressId ||
                            loading ||
                            shipping.processing ||
                            payment.processing
                        }
                        onClick={() => void getRates()}
                    >
                        {loading ? 'Memuat tarif…' : 'Cari tarif pengiriman'}
                    </Button>
                    <p role="status" className="text-destructive text-sm">
                        {error}
                    </p>
                    <InputError
                        message={Object.values(shipping.errors).join(' ')}
                    />
                    {rates.map((rate) => (
                        <Button
                            key={`${rate.courier_company}-${rate.courier_type}`}
                            type="button"
                            variant="outline"
                            className="h-auto justify-between whitespace-normal"
                            disabled={shipping.processing || payment.processing}
                            onClick={() => selectRate(rate)}
                        >
                            <span>
                                {rate.courier_company}{' '}
                                {rate.courier_service_name || rate.courier_type}{' '}
                                {rate.duration}
                            </span>
                            <span>{rupiah(rate.price)}</span>
                        </Button>
                    ))}
                </div>
            )}
            {summary.shipping_selected && (
                <form onSubmit={submit} className="grid gap-3">
                    <dl className="grid gap-2 text-sm">
                        <div className="flex justify-between gap-3">
                            <dt>Sisa tagihan</dt>
                            <dd className="font-semibold">
                                {rupiah(summary.outstanding)}
                            </dd>
                        </div>
                        <div className="flex justify-between gap-3">
                            <dt>Saldo tersedia</dt>
                            <dd className="font-semibold">{rupiah(balance)}</dd>
                        </div>
                    </dl>
                    <InputError
                        message={Object.values(payment.errors).join(' ')}
                    />
                    {enoughBalance ? (
                        <Button
                            disabled={
                                payment.processing ||
                                shipping.processing ||
                                changingShipping
                            }
                        >
                            Bayar dengan Saldo
                        </Button>
                    ) : (
                        <p className="text-sm">
                            Saldo belum cukup.{' '}
                            <Link
                                className="text-primary underline"
                                href="/customer/dashboard/wallets"
                            >
                                Isi saldo
                            </Link>
                        </p>
                    )}
                    {!changingShipping && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={payment.processing || shipping.processing}
                            onClick={() => setChangingShipping(true)}
                        >
                            Pilih ulang pengiriman
                        </Button>
                    )}
                </form>
            )}
        </div>
    );
}
