<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Services\Library\LibraryStickerService;
use App\Support\Access\LibraryScope;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sticker sheet as a PDF (L-11), opened from the Books screen in a new
 * tab. The route's `can:library.books` lets the librarian in; LibraryScope
 * then keeps them to their own library - another library's id is a 403.
 *
 * Query: library, mode (today | range | books | copies), from / to for a
 * range, books[] / copies[] ids, start (first unused sticker on the sheet).
 */
class LibraryStickerController extends Controller
{
    public function __invoke(Request $request, LibraryStickerService $stickers, LibraryScope $scope): Response
    {
        $data = $request->validate([
            'library' => ['required', 'integer'],
            'mode' => ['required', 'string', 'in:'.implode(',', LibraryStickerService::MODES)],
            'from' => ['nullable', 'string', 'max:30'],
            'to' => ['nullable', 'string', 'max:30'],
            'books' => ['nullable', 'array', 'max:'.LibraryStickerService::MAX],
            'books.*' => ['integer'],
            'copies' => ['nullable', 'array', 'max:'.LibraryStickerService::MAX],
            'copies.*' => ['integer'],
            'start' => ['nullable', 'integer', 'min:1', 'max:'.LibraryStickerService::PER_SHEET],
        ]);

        $library = Library::query()->findOrFail($data['library']);
        $scope->authorize($library);

        try {
            $copies = $stickers->copies($library, $data);
        } catch (DomainRefusal $refusal) {
            abort(422, $refusal->getMessage());
        }

        abort_if($copies->isEmpty(), 404, __('No copies match — nothing to print.'));

        return $stickers->pdf($library, $copies, (int) ($data['start'] ?? 1))
            ->stream(Str::slug($library->name.' stickers').'.pdf');
    }
}
