import { useRef } from 'react';
import { useForm } from '@inertiajs/react';
import { ImagePlus, Star, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import admin from '@/routes/admin';
import type { Book, BookImage } from '@/types/admin';

const imageTypes = 'image/jpeg,image/png,image/webp';

export function BookImages({ book }: { book: Book }) {
    const input = useRef<HTMLInputElement>(null);
    const upload = useForm<{ images: File[] }>({ images: [] });
    const error = Object.values(upload.errors)[0];

    return (
        <Card>
            <CardHeader>
                <CardTitle>Gambar Buku</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
                {book.images?.length ? (
                    <div className="grid gap-4 sm:grid-cols-2">
                        {book.images.map((image) => (
                            <ImageCard
                                key={image.id}
                                book={book}
                                image={image}
                            />
                        ))}
                    </div>
                ) : (
                    <p className="text-muted-foreground text-sm">
                        Belum ada gambar.
                    </p>
                )}
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        upload.post(admin.books.images.store.url(book.id), {
                            preserveScroll: true,
                            onSuccess: () => {
                                upload.setDefaults('images', []);
                                upload.reset();
                                if (input.current) input.current.value = '';
                            },
                        });
                    }}
                    className="space-y-2"
                >
                    <Label htmlFor="book-images">Tambah gambar</Label>
                    <div className="flex flex-col gap-3 sm:flex-row">
                        <Input
                            ref={input}
                            id="book-images"
                            type="file"
                            accept={imageTypes}
                            multiple
                            disabled={upload.processing}
                            onChange={(event) =>
                                upload.setData(
                                    'images',
                                    Array.from(event.target.files ?? []),
                                )
                            }
                        />
                        <Button
                            type="submit"
                            disabled={
                                !upload.data.images.length || upload.processing
                            }
                        >
                            <ImagePlus className="size-4" />
                            Unggah
                        </Button>
                    </div>
                    {error && (
                        <p role="alert" className="text-destructive text-sm">
                            {error}
                        </p>
                    )}
                </form>
            </CardContent>
        </Card>
    );
}

function ImageCard({ book, image }: { book: Book; image: BookImage }) {
    const input = useRef<HTMLInputElement>(null);
    const params = { book: book.id, image: image.id };
    const form = useForm({
        _method: 'PATCH',
        alt_text: image.alt_text ?? '',
        is_primary: null as boolean | null,
        image: null as File | null,
    });
    const removal = useForm({});
    const processing = form.processing || removal.processing;

    return (
        <div className="overflow-hidden rounded-lg border">
            <img
                src={image.url}
                alt={image.alt_text || book.title}
                className="aspect-[4/3] w-full object-cover"
            />
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    form.transform((data) => ({
                        ...data,
                        is_primary: data.is_primary ?? image.is_primary,
                    }));
                    form.post(admin.books.images.update.url(params), {
                        forceFormData: true,
                        preserveScroll: true,
                        onSuccess: () => {
                            form.setDefaults({
                                alt_text: form.data.alt_text,
                                image: null,
                                is_primary: null,
                            });
                            form.reset('image', 'is_primary');
                            if (input.current) input.current.value = '';
                        },
                    });
                }}
                className="space-y-2 p-3"
            >
                <fieldset disabled={processing} className="space-y-2">
                    <div className="flex items-center justify-between">
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={
                                    form.data.is_primary ?? image.is_primary
                                }
                                onChange={(event) =>
                                    form.setData(
                                        'is_primary',
                                        event.target.checked,
                                    )
                                }
                            />
                            Gambar utama
                        </label>
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            aria-label="Hapus gambar"
                            onClick={() => {
                                if (confirm('Hapus gambar ini?'))
                                    removal.delete(
                                        admin.books.images.destroy.url(params),
                                        { preserveScroll: true },
                                    );
                            }}
                        >
                            <Trash2 className="text-destructive size-4" />
                        </Button>
                    </div>
                    <Label htmlFor={`alt-${image.id}`}>Teks alternatif</Label>
                    <Input
                        id={`alt-${image.id}`}
                        value={form.data.alt_text}
                        onChange={(event) =>
                            form.setData('alt_text', event.target.value)
                        }
                    />
                    <Label htmlFor={`file-${image.id}`}>
                        Ganti file gambar
                    </Label>
                    <Input
                        ref={input}
                        id={`file-${image.id}`}
                        type="file"
                        accept={imageTypes}
                        onChange={(event) =>
                            form.setData(
                                'image',
                                event.target.files?.[0] ?? null,
                            )
                        }
                    />
                    <Button type="submit" size="sm" variant="outline">
                        <Star className="size-3" />
                        Simpan Gambar
                    </Button>
                </fieldset>
                {Object.values(form.errors).map((error) => (
                    <p
                        key={error}
                        role="alert"
                        className="text-destructive text-sm"
                    >
                        {error}
                    </p>
                ))}
            </form>
        </div>
    );
}
