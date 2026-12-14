import { useRef, useState, type FormEvent } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    CalendarDays,
    RotateCcw,
    Search,
    ShoppingBag,
    SlidersHorizontal,
    UserRound,
} from 'lucide-react';
import { AdminListFilterErrors } from '@/components/admin/shared/admin-list-filter-errors';
import { AdminListLayout } from '@/components/admin/shared/admin-list-layout';
import { Pagination } from '@/components/admin/shared/pagination';
import { SortableHeading } from '@/components/admin/shared/sortable-heading';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { exactRupiah, formatDate } from '@/lib/format';
import admin from '@/routes/admin';
import type { Customer, Paginated } from '@/types/admin';

type Filters = Partial<
    Record<
        | 'search'
        | 'verification_status'
        | 'date_from'
        | 'date_to'
        | 'sort'
        | 'sort_direction',
        string
    >
>;
type Props = { customers: Paginated<Customer>; filters: Filters };

const selectClass =
    'border-input bg-background focus:border-ring focus:ring-ring/20 h-10 rounded-md border px-3 text-sm outline-none focus:ring-4';

const emptyEdit = {
    email: '',
    password: '',
    password_confirmation: '',
    current_password: '',
};

const editFields = [
    { name: 'email', label: 'Email', autoComplete: 'off' },
    {
        name: 'password',
        label: 'Password baru (opsional)',
        autoComplete: 'new-password',
    },
    {
        name: 'password_confirmation',
        label: 'Konfirmasi password baru',
        autoComplete: 'new-password',
    },
    {
        name: 'current_password',
        label: 'Password admin',
        autoComplete: 'current-password',
    },
] as const;

export default function CustomersIndex({ customers, filters }: Props) {
    const [selectedCustomer, setSelectedCustomer] = useState<Customer | null>(
        null,
    );
    const adjustment = useForm({ direction: 'credit', amount: '', reason: '' });
    const [editingCustomer, setEditingCustomer] = useState<Customer | null>(
        null,
    );
    const editTrigger = useRef<HTMLButtonElement>(null);
    const searchInput = useRef<HTMLInputElement>(null);
    const savingCustomer = useRef(false);
    const edit = useForm(emptyEdit);

    const closeEdit = () => {
        edit.resetAndClearErrors();
        setEditingCustomer(null);
    };

    const updateCustomer = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!editingCustomer || savingCustomer.current) return;

        edit.patch(admin.customers.update.url(editingCustomer.id), {
            preserveScroll: true,
            onStart: () => {
                savingCustomer.current = true;
            },
            onSuccess: closeEdit,
            onFinish: () => {
                savingCustomer.current = false;
            },
        });
    };

    const adjustWallet = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!selectedCustomer) return;
        adjustment.patch(`/admin/customers/${selectedCustomer.id}/wallet`, {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedCustomer(null);
                adjustment.reset();
            },
        });
    };
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        router.get(
            admin.customers.index(),
            Object.fromEntries(new FormData(event.currentTarget).entries()),
            { preserveState: true, replace: true },
        );
    };
    const sortBy = (sort: string) =>
        router.get(
            admin.customers.index(),
            {
                ...filters,
                sort,
                sort_direction:
                    filters.sort === sort && filters.sort_direction === 'asc'
                        ? 'desc'
                        : 'asc',
            },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title="Customer" />
            <AdminListLayout
                title="Customer"
                description="Lihat profil dan aktivitas belanja setiap customer."
                icon={UserRound}
            >
                <Card className="border-border/90 shadow-sm">
                    <CardContent className="py-3 sm:py-1">
                        <form
                            key={JSON.stringify(filters)}
                            onSubmit={submit}
                            className="grid gap-4 md:grid-cols-2 xl:grid-cols-[1.4fr_1fr_1fr_1.1fr_auto_auto] xl:items-end"
                        >
                            <label className="text-foreground grid gap-2 text-xs font-bold">
                                <span className="flex items-center gap-2">
                                    <Search className="text-primary size-4" />{' '}
                                    Nama / Email / Telepon
                                </span>
                                <Input
                                    ref={searchInput}
                                    name="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari customer"
                                    className="bg-background h-10"
                                />
                            </label>
                            <label className="text-foreground grid gap-2 text-xs font-bold">
                                <span className="flex items-center gap-2">
                                    <CalendarDays className="text-primary size-4" />{' '}
                                    Dari Tanggal
                                </span>
                                <Input
                                    type="date"
                                    name="date_from"
                                    defaultValue={filters.date_from ?? ''}
                                    className="bg-background h-10"
                                />
                            </label>
                            <label className="text-foreground grid gap-2 text-xs font-bold">
                                <span className="flex items-center gap-2">
                                    <CalendarDays className="text-primary size-4" />{' '}
                                    Sampai Tanggal
                                </span>
                                <Input
                                    type="date"
                                    name="date_to"
                                    defaultValue={filters.date_to ?? ''}
                                    className="bg-background h-10"
                                />
                            </label>
                            <label className="text-foreground grid gap-2 text-xs font-bold">
                                <span>Status Verifikasi</span>
                                <select
                                    name="verification_status"
                                    defaultValue={
                                        filters.verification_status ?? ''
                                    }
                                    className={selectClass}
                                >
                                    <option value="">Semua Customer</option>
                                    <option value="verified">
                                        Terverifikasi
                                    </option>
                                    <option value="unverified">
                                        Belum Terverifikasi
                                    </option>
                                </select>
                            </label>
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() =>
                                    router.get(admin.customers.index())
                                }
                                className="h-10 px-4"
                            >
                                <RotateCcw /> Reset
                            </Button>
                            <Button type="submit" className="h-10 px-5">
                                <SlidersHorizontal /> Terapkan Filter
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <AdminListFilterErrors />
                <Card className="border-border/90 overflow-hidden shadow-sm">
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[1120px] text-left text-sm">
                                <thead className="bg-muted/85 text-muted-foreground border-b text-xs font-semibold">
                                    <tr>
                                        <SortableHeading
                                            label="Nama"
                                            field="name"
                                            sort={filters.sort}
                                            direction={filters.sort_direction}
                                            onSort={sortBy}
                                        />
                                        <SortableHeading
                                            label="Email"
                                            field="email"
                                            sort={filters.sort}
                                            direction={filters.sort_direction}
                                            onSort={sortBy}
                                        />
                                        <SortableHeading
                                            label="Telepon"
                                            field="phone"
                                            sort={filters.sort}
                                            direction={filters.sort_direction}
                                            onSort={sortBy}
                                        />
                                        <th scope="col" className="px-4 py-4">
                                            Verifikasi
                                        </th>
                                        <SortableHeading
                                            label="Pesanan"
                                            field="orders_count"
                                            sort={filters.sort}
                                            direction={filters.sort_direction}
                                            onSort={sortBy}
                                            align="right"
                                        />
                                        <SortableHeading
                                            label="Saldo Wallet"
                                            field="wallet_balance"
                                            sort={filters.sort}
                                            direction={filters.sort_direction}
                                            onSort={sortBy}
                                            align="right"
                                        />
                                        <SortableHeading
                                            label="Bergabung"
                                            field="created_at"
                                            sort={filters.sort}
                                            direction={filters.sort_direction}
                                            onSort={sortBy}
                                        />
                                        <th
                                            scope="col"
                                            className="px-4 py-4 text-right"
                                        >
                                            Aksi
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-border/80 divide-y bg-white">
                                    {customers.data.map((customer) => (
                                        <tr
                                            key={customer.id}
                                            className="hover:bg-muted/45 transition-colors"
                                        >
                                            <td className="text-foreground px-4 py-3.5 font-semibold">
                                                <Link
                                                    href={`/admin/customers/${customer.id}`}
                                                    className="hover:text-primary hover:underline"
                                                >
                                                    {customer.name}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-3.5">
                                                {customer.email}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                {customer.phone ?? '-'}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <span
                                                    className={
                                                        customer.email_verified_at
                                                            ? 'rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700'
                                                            : 'rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700'
                                                    }
                                                >
                                                    {customer.email_verified_at
                                                        ? 'Terverifikasi'
                                                        : 'Belum terverifikasi'}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3.5 text-right">
                                                <span className="inline-flex items-center justify-end gap-1.5">
                                                    <ShoppingBag className="text-muted-foreground size-3.5" />
                                                    {customer.orders_count}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3.5 text-right font-semibold">
                                                {exactRupiah(
                                                    customer.wallet_balance,
                                                )}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                {formatDate(
                                                    customer.created_at,
                                                )}
                                            </td>
                                            <td className="px-4 py-3.5 text-right whitespace-nowrap">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="mr-2 h-11 sm:h-8"
                                                    aria-label={`Edit ${customer.name}, ${customer.email}`}
                                                    onClick={(event) => {
                                                        editTrigger.current =
                                                            event.currentTarget;
                                                        edit.setData({
                                                            ...emptyEdit,
                                                            email: customer.email,
                                                        });
                                                        edit.clearErrors();
                                                        setEditingCustomer(
                                                            customer,
                                                        );
                                                    }}
                                                >
                                                    Edit
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    className="mr-2"
                                                    onClick={() => {
                                                        adjustment.reset();
                                                        adjustment.clearErrors();
                                                        setSelectedCustomer(
                                                            customer,
                                                        );
                                                    }}
                                                >
                                                    Ubah Saldo
                                                </Button>
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <Link
                                                        href={`/admin/customers/${customer.id}`}
                                                    >
                                                        Detail
                                                    </Link>
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                    {customers.data.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={8}
                                                className="text-muted-foreground px-4 py-12 text-center"
                                            >
                                                Customer tidak ditemukan.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                        <div className="border-t bg-white px-4 py-4 sm:px-5">
                            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                                <p className="text-muted-foreground text-xs">
                                    Menampilkan {customers.meta.from ?? 0}–
                                    {customers.meta.to ?? 0} dari{' '}
                                    {customers.meta.total} customer
                                </p>
                                <Pagination links={customers.meta.links} />
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </AdminListLayout>
            <Dialog
                open={editingCustomer !== null}
                onOpenChange={(open) => {
                    if (!open && !savingCustomer.current) closeEdit();
                }}
            >
                <DialogContent
                    className="max-h-[calc(100dvh-2rem)] overflow-y-auto"
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        const trigger = editTrigger.current;
                        (trigger?.isConnected
                            ? trigger
                            : searchInput.current
                        )?.focus({
                            preventScroll: true,
                        });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Edit Customer</DialogTitle>
                        <DialogDescription className="break-words">
                            {editingCustomer?.name}. Perubahan email memerlukan
                            verifikasi ulang.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={updateCustomer} className="space-y-4">
                        {editFields.map(({ name, label, autoComplete }) => {
                            const id = `edit-customer-${name}`;
                            const error = edit.errors[name];
                            const field = {
                                id,
                                name,
                                autoComplete,
                                value: edit.data[name],
                                onChange: (
                                    event: React.ChangeEvent<HTMLInputElement>,
                                ) => edit.setData(name, event.target.value),
                                readOnly: edit.processing,
                                'aria-invalid': Boolean(error),
                                'aria-describedby': error
                                    ? `${id}-error`
                                    : undefined,
                            };

                            return (
                                <div key={name} className="grid gap-2">
                                    <label
                                        htmlFor={id}
                                        className="text-sm font-medium"
                                    >
                                        {label}
                                    </label>
                                    {name === 'email' ? (
                                        <Input
                                            {...field}
                                            type="email"
                                            required
                                            maxLength={150}
                                        />
                                    ) : (
                                        <PasswordInput
                                            {...field}
                                            required={
                                                name === 'current_password' ||
                                                (name ===
                                                    'password_confirmation' &&
                                                    Boolean(edit.data.password))
                                            }
                                        />
                                    )}
                                    <InputError
                                        id={`${id}-error`}
                                        role="alert"
                                        message={error}
                                    />
                                </div>
                            );
                        })}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11 sm:h-9"
                                disabled={edit.processing}
                                onClick={closeEdit}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                className="h-11 sm:h-9"
                                disabled={edit.processing}
                            >
                                {edit.processing
                                    ? 'Menyimpan...'
                                    : 'Simpan perubahan'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog
                open={selectedCustomer !== null}
                onOpenChange={(open) => {
                    if (!open && !adjustment.processing)
                        setSelectedCustomer(null);
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Ubah Saldo</DialogTitle>
                        <DialogDescription>
                            {selectedCustomer?.name} ({selectedCustomer?.email})
                            — Saldo saat ini:{' '}
                            {exactRupiah(
                                selectedCustomer?.wallet_balance ?? '0.00',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={adjustWallet} className="space-y-4">
                        <label className="grid gap-2 text-sm font-medium">
                            Jenis perubahan
                            <select
                                className={selectClass}
                                value={adjustment.data.direction}
                                onChange={(event) =>
                                    adjustment.setData(
                                        'direction',
                                        event.target.value,
                                    )
                                }
                                disabled={adjustment.processing}
                            >
                                <option value="credit">Tambah saldo</option>
                                <option value="debit">Kurangi saldo</option>
                            </select>
                            <InputError message={adjustment.errors.direction} />
                        </label>
                        <label className="grid gap-2 text-sm font-medium">
                            Nominal (Rp)
                            <Input
                                inputMode="decimal"
                                required
                                pattern="(0|[1-9][0-9]{0,12})(\.[0-9]{1,2})?"
                                value={adjustment.data.amount}
                                onChange={(event) =>
                                    adjustment.setData(
                                        'amount',
                                        event.target.value,
                                    )
                                }
                                disabled={adjustment.processing}
                                aria-describedby="adjustment-amount-help"
                            />
                            <span
                                id="adjustment-amount-help"
                                className="text-muted-foreground text-xs"
                            >
                                Nominal positif, tanpa pemisah ribuan. Gunakan
                                titik untuk desimal.
                            </span>
                            <InputError message={adjustment.errors.amount} />
                        </label>
                        <label className="grid gap-2 text-sm font-medium">
                            Alasan
                            <Textarea
                                required
                                maxLength={2000}
                                value={adjustment.data.reason}
                                onChange={(event) =>
                                    adjustment.setData(
                                        'reason',
                                        event.target.value,
                                    )
                                }
                                disabled={adjustment.processing}
                            />
                            <InputError message={adjustment.errors.reason} />
                        </label>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={adjustment.processing}
                                onClick={() => setSelectedCustomer(null)}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={adjustment.processing}
                            >
                                {adjustment.processing
                                    ? 'Menyimpan...'
                                    : 'Simpan perubahan'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

CustomersIndex.layout = {
    breadcrumbs: [{ title: 'Customer', href: admin.customers.index() }],
};
