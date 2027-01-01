import { Head, Link } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { BookImages } from '@/components/admin/books/book-images';
import { PageHeader } from '@/components/admin/shared/page-header';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDate, rupiah } from '@/lib/format';
import admin from '@/routes/admin';
import type { Book, StockMovement } from '@/types/admin';

export default function BookShow({
    book,
}: {
    book: Book & { stock_movements?: StockMovement[] };
}) {
    return (
        <>
            <Head title={book.title} />
            <main className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title={book.title}
                    description={`${book.author} · ${book.isbn || 'ISBN tidak tersedia'}`}
                    actions={
                        <Button asChild>
                            <Link href={admin.books.edit(book.id)}>
                                <Pencil className="mr-2 size-4" />
                                Edit Buku
                            </Link>
                        </Button>
                    }
                />
                <div className="grid gap-6 xl:grid-cols-[1.4fr_1fr]">
                    <div className="space-y-6">
                        <BookImages book={book} />
                        <Card>
                            <CardHeader>
                                <CardTitle>Deskripsi</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <p className="text-muted-foreground text-sm leading-6 whitespace-pre-wrap">
                                    {book.description || 'Tidak ada sinopsis.'}
                                </p>
                            </CardContent>
                        </Card>
                    </div>
                    <div className="space-y-6">
                        <Card>
                            <CardHeader>
                                <CardTitle>Ringkasan</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4 text-sm">
                                <Info
                                    label="Harga"
                                    value={rupiah(book.price)}
                                />
                                <Info label="Stok" value={String(book.stock)} />
                                <Info
                                    label="Status"
                                    value={
                                        book.is_active ? 'Aktif' : 'Nonaktif'
                                    }
                                />
                                <Info
                                    label="Kategori"
                                    value={
                                        book.categories
                                            ?.map((category) => category.name)
                                            .join(', ') || '-'
                                    }
                                />
                                <Info
                                    label="Diperbarui"
                                    value={formatDate(book.updated_at)}
                                />
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>Riwayat Stok Terakhir</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                {book.stock_movements?.map((movement) => (
                                    <div
                                        key={movement.id}
                                        className="border-b pb-3 last:border-0"
                                    >
                                        <div className="flex justify-between">
                                            <span className="font-medium">
                                                {movement.type}
                                            </span>
                                            <span
                                                className={
                                                    movement.quantity >= 0
                                                        ? 'text-success'
                                                        : 'text-destructive'
                                                }
                                            >
                                                {movement.quantity > 0
                                                    ? '+'
                                                    : ''}
                                                {movement.quantity}
                                            </span>
                                        </div>
                                        <p className="text-muted-foreground text-xs">
                                            {formatDate(movement.created_at)}
                                        </p>
                                    </div>
                                ))}
                                {!book.stock_movements?.length && (
                                    <p className="text-muted-foreground text-sm">
                                        Belum ada riwayat.
                                    </p>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </main>
        </>
    );
}

function Info({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex justify-between gap-4">
            <span className="text-muted-foreground">{label}</span>
            <strong className="text-right">{value}</strong>
        </div>
    );
}

BookShow.layout = {
    breadcrumbs: [
        { title: 'Buku', href: admin.books.index() },
        { title: 'Detail Buku', href: admin.books.index() },
    ],
};
