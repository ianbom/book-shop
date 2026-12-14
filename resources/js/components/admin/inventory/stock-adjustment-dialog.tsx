import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import admin from '@/routes/admin';
import type { Book, StockMovementType } from '@/types/admin';

type AdjustmentType = Extract<
    StockMovementType,
    'adjustment_in' | 'adjustment_out'
>;

export type StockAdjustmentSelection = {
    book: Pick<Book, 'id' | 'title' | 'stock'>;
    trigger: HTMLButtonElement;
};

export function StockAdjustmentDialog({
    selection: { book, trigger },
    onClose,
}: {
    selection: StockAdjustmentSelection;
    onClose: () => void;
}) {
    const form = useForm<{
        book_id: number;
        type: AdjustmentType;
        quantity: string;
        note: string;
    }>({ book_id: book.id, type: 'adjustment_in', quantity: '1', note: '' });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (form.processing) return;

        form.post(admin.inventory.adjustments.store.url(), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && onClose()}
        >
            <DialogContent
                className="max-h-[90dvh] overflow-y-auto"
                onCloseAutoFocus={(event) => {
                    if (trigger.isConnected) {
                        event.preventDefault();
                        trigger.focus({ preventScroll: true });
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>Sesuaikan Stok</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {book.title} · Stok saat ini {book.stock}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit}>
                    <fieldset disabled={form.processing} className="space-y-4">
                        <InputError
                            message={form.errors.book_id}
                            role="alert"
                        />
                        <div className="grid gap-2">
                            <Label htmlFor="stock-adjustment-type">Tipe</Label>
                            <select
                                id="stock-adjustment-type"
                                className="bg-background h-10 rounded-md border px-3 text-sm"
                                value={form.data.type}
                                aria-invalid={!!form.errors.type}
                                aria-describedby={
                                    form.errors.type
                                        ? 'stock-type-error'
                                        : undefined
                                }
                                onChange={(event) =>
                                    form.setData(
                                        'type',
                                        event.target.value as AdjustmentType,
                                    )
                                }
                            >
                                <option value="adjustment_in">
                                    Stok Masuk
                                </option>
                                <option value="adjustment_out">
                                    Stok Keluar
                                </option>
                            </select>
                            <InputError
                                id="stock-type-error"
                                message={form.errors.type}
                                role="alert"
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="stock-adjustment-quantity">
                                Jumlah
                            </Label>
                            <Input
                                id="stock-adjustment-quantity"
                                type="number"
                                min="1"
                                required
                                value={form.data.quantity}
                                aria-invalid={!!form.errors.quantity}
                                aria-describedby={
                                    form.errors.quantity
                                        ? 'stock-quantity-error'
                                        : undefined
                                }
                                onChange={(event) =>
                                    form.setData('quantity', event.target.value)
                                }
                            />
                            <InputError
                                id="stock-quantity-error"
                                message={form.errors.quantity}
                                role="alert"
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="stock-adjustment-note">
                                Catatan (opsional)
                            </Label>
                            <Textarea
                                id="stock-adjustment-note"
                                maxLength={2000}
                                value={form.data.note}
                                aria-invalid={!!form.errors.note}
                                aria-describedby={
                                    form.errors.note
                                        ? 'stock-note-error'
                                        : undefined
                                }
                                onChange={(event) =>
                                    form.setData('note', event.target.value)
                                }
                            />
                            <InputError
                                id="stock-note-error"
                                message={form.errors.note}
                                role="alert"
                            />
                        </div>
                        <Button
                            type="submit"
                            className="w-full"
                            disabled={form.processing}
                        >
                            {form.processing
                                ? 'Menyimpan…'
                                : 'Simpan Penyesuaian'}
                        </Button>
                    </fieldset>
                </form>
            </DialogContent>
        </Dialog>
    );
}
