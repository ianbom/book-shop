<?php

namespace Tests\Feature\Admin;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BookFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_automatically_sets_shipping_category_with_or_without_a_client_value(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        foreach ([[], ['shipping_category' => 'fashion']] as $categoryInput) {
            $data = [...$this->bookData(), ...$categoryInput];
            $this->post(route('admin.books.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertDatabaseHas('books', [
                'slug' => $data['slug'], 'shipping_category' => 'others', 'stock' => 2, 'is_active' => false,
            ]);
        }
    }

    public function test_edit_normalizes_shipping_category_without_changing_stock_or_preventing_inactive_books(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        foreach ([[], ['shipping_category' => 'fashion']] as $categoryInput) {
            $book = Book::factory()->create(['shipping_category' => 'hobby', 'stock' => 7]);
            $data = [...$this->bookData(), 'slug' => $book->slug, ...$categoryInput];
            $this->put(route('admin.books.update', $book), $data)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertDatabaseHas('books', [
                'id' => $book->id, 'shipping_category' => 'others', 'stock' => 7, 'is_active' => false,
            ]);
        }
    }

    public function test_admin_can_manage_images_from_the_edit_page(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $book = Book::factory()->create(['stock' => 7]);
        $edit = route('admin.books.edit', $book);

        $this->get($edit)->assertInertia(fn (Assert $page) => $page
            ->component('admin/books/edit')->has('book.images', 0));

        $this->from($edit)->post(route('admin.books.images.store', $book), [
            'images' => [UploadedFile::fake()->image('cover.jpg'), UploadedFile::fake()->image('back.png')],
        ])->assertSessionHasNoErrors()->assertRedirect($edit);
        [$cover, $back] = $book->images()->orderBy('sort_order')->get()->all();
        $oldPath = $back->image_path;
        $update = route('admin.books.images.update', [$book, $back]);

        $this->from($edit)->post($update, [
            '_method' => 'PATCH', 'is_primary' => '1', 'image' => UploadedFile::fake()->create('invalid.txt'),
        ])->assertSessionHasErrors('image')->assertRedirect($edit);
        $this->assertSame($oldPath, $back->fresh()->image_path);
        Storage::disk('public')->assertExists($oldPath);

        $this->from($edit)->post($update, [
            '_method' => 'PATCH', 'is_primary' => '1', 'alt_text' => 'Sampul baru',
            'image' => UploadedFile::fake()->image('replacement.png'),
        ])->assertSessionHasNoErrors()->assertRedirect($edit);

        $this->assertFalse($cover->fresh()->is_primary);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($back->fresh()->image_path);
        foreach (['edit', 'show'] as $pageName) {
            $this->get(route('admin.books.'.$pageName, $book))->assertInertia(fn (Assert $page) => $page
                ->component('admin/books/'.$pageName)
                ->where('book.images.1.alt_text', 'Sampul baru')
                ->where('book.images.1.is_primary', true));
        }

        $this->from($edit)->delete(route('admin.books.images.destroy', [$book, $back]))
            ->assertRedirect($edit);

        $this->assertSame(1, $book->images()->count());
        $this->assertTrue($cover->fresh()->is_primary);
        $this->assertSame(7, $book->fresh()->stock);
    }

    private function bookData(): array
    {
        $data = Book::factory()->make()->getAttributes();
        unset($data['shipping_category']);

        return [...$data, 'initial_stock' => 2, 'is_active' => false, 'category_ids' => []];
    }
}
