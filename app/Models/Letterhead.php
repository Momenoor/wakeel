<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The page a letter is printed on: the scanned letterhead as a full-page
 * background (a different one for the pages after the first, if needed),
 * a watermark, the margins the letter text flows between, the signature
 * and stamp, and freely placed elements — the reference number and date
 * top-left, a logo, text boxes, lines, the page number.
 *
 * An element: {type, page: first|all|rest, x, y, width (all mm from the
 * page's top-left), content, font_size, bold, align (left, center, right,
 * justify), color, wrap (text boxes: lines break at the width; on unless
 * turned off)}.
 */
#[Fillable('name', 'is_default', 'orientation', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left', 'other_margin_top', 'other_margin_bottom', 'first_page_background', 'other_pages_background', 'watermark_type', 'watermark_text', 'watermark_image', 'watermark_opacity', 'signature_image', 'signature_height', 'stamp_image', 'stamp_height', 'elements')]
class Letterhead extends Model
{
    public const DISK = 'public';

    public const DIRECTORY = 'letterheads';

    /** A4, in millimetres. */
    public const PAGE_WIDTH = 210;

    public const PAGE_HEIGHT = 297;

    public const ELEMENT_TYPES = ['reference', 'date', 'text', 'image', 'logo', 'line', 'page_number'];

    /**
     * An element shown on every page right after the text — not at a set
     * place: the attendees' signatures under the minutes' text.
     */
    public const AFTER_TEXT = 'after_text';

    /** The page corner an element's x and y are measured from. */
    public const ANCHORS = ['top-left', 'top-right', 'bottom-left', 'bottom-right'];

    /** How an element's text lines up in its box: justify spreads each full line to both edges. */
    public const ALIGNS = ['left', 'center', 'right', 'justify'];

    /**
     * An element's alignment, or $default when it has none (or one not offered).
     *
     * @param  array<string, mixed>  $element
     */
    public static function align(array $element, string $default = 'left'): string
    {
        return in_array($element['align'] ?? null, self::ALIGNS, true) ? $element['align'] : $default;
    }

    /**
     * Whether a text box's lines break at its width — as every element's
     * did before the option, so one without it does. Not wrapped: each line
     * typed stays whole on one line, the box as wide as its longest.
     *
     * @param  array<string, mixed>  $element
     */
    public static function wraps(array $element): bool
    {
        return ($element['type'] ?? 'text') !== 'text' || ! array_key_exists('wrap', $element) || (bool) $element['wrap'];
    }

    /**
     * Whether an element is drawn at its width: all but a text box not
     * wrapped — unless justified, which fills the width (a loop's items
     * spread across it).
     *
     * @param  array<string, mixed>  $element
     */
    public static function hasWidth(array $element): bool
    {
        return self::wraps($element) || self::align($element) === 'justify';
    }

    /**
     * An element's corner: its x is from the left or the right edge of the
     * page, its y from the top or the bottom.
     *
     * @param  array<string, mixed>  $element
     * @return array{0: 'top'|'bottom', 1: 'left'|'right'}
     */
    public static function anchor(array $element): array
    {
        $anchor = in_array($element['anchor'] ?? null, self::ANCHORS, true) ? $element['anchor'] : 'top-left';

        return explode('-', $anchor);
    }

    /**
     * An element's top-left corner in mm from the page's, whatever corner
     * it is placed from — its height as given (images: their height at
     * their width).
     *
     * @param  array<string, mixed>  $element
     * @return array{0: float, 1: float}
     */
    public static function topLeft(array $element, float $pageWidth, float $pageHeight, float $height = 0, ?float $width = null): array
    {
        [$vertical, $horizontal] = self::anchor($element);
        $x = (float) ($element['x'] ?? 0);
        $y = (float) ($element['y'] ?? 0);

        return [
            $horizontal === 'right' ? $pageWidth - $x - ($width ?? (float) ($element['width'] ?? 60)) : $x,
            $vertical === 'bottom' ? $pageHeight - $y - $height : $y,
        ];
    }

    public function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'elements' => 'array',
            'margin_top' => 'float',
            'margin_right' => 'float',
            'margin_bottom' => 'float',
            'margin_left' => 'float',
            'other_margin_top' => 'float',
            'other_margin_bottom' => 'float',
            'signature_height' => 'float',
            'stamp_height' => 'float',
            'watermark_opacity' => 'float',
        ];
    }

    protected static function booted(): void
    {
        // Only one default letterhead.
        static::saved(function (Letterhead $letterhead): void {
            if ($letterhead->is_default) {
                static::query()->whereKeyNot($letterhead->getKey())->where('is_default', true)->update(['is_default' => false]);
            }
        });
    }

    /** Its uploaded images (the elements' images and logos besides). */
    public const IMAGES = ['first_page_background', 'other_pages_background', 'watermark_image', 'signature_image', 'stamp_image'];

    /**
     * Made a copy of another (its replica, not saved yet): "<name> (copy)",
     * never the default, and its images copied to files of its own — so
     * changing or deleting one letterhead's image leaves the other's.
     */
    public function prepareAsCopy(): void
    {
        $this->name = __(':name (copy)', ['name' => $this->name]);
        $this->is_default = false;

        foreach (self::IMAGES as $image) {
            $this->{$image} = $this->copyFile($this->{$image});
        }

        $this->elements = collect($this->elements ?? [])
            ->map(fn (array $element) => in_array($element['type'] ?? null, ['image', 'logo'], true)
                ? [...$element, 'content' => $this->copyFile($element['content'] ?? null)]
                : $element)
            ->all();
    }

    /** A copy of an uploaded file, under a name of its own; none (or missing): as it was. */
    private function copyFile(?string $path): ?string
    {
        $disk = Storage::disk(self::DISK);

        if (blank($path) || ! $disk->exists($path)) {
            return $path;
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $copy = self::DIRECTORY.'/'.Str::random(40).($extension !== '' ? ".{$extension}" : '');
        $disk->copy($path, $copy);

        return $copy;
    }

    public function templates(): HasMany
    {
        return $this->hasMany(LetterTemplate::class);
    }

    public static function default(): ?self
    {
        return static::query()->where('is_default', true)->first() ?? static::query()->oldest('id')->first();
    }

    /**
     * Plain paper, for when no letterhead has been set up yet: the default
     * margins and elements (reference and date top-left, page number).
     */
    public static function fallback(): self
    {
        return new self([
            'name' => 'Plain',
            'orientation' => 'portrait',
            'margin_top' => 45,
            'margin_right' => 20,
            'margin_bottom' => 30,
            'margin_left' => 20,
            'watermark_type' => 'none',
            'elements' => self::defaultElements(),
        ]);
    }

    /** Nothing on the page but the text, near its edges: an invoice's or a receipt's design without a letterhead. */
    public static function plain(): self
    {
        return new self([
            'name' => 'Plain',
            'orientation' => 'portrait',
            'margin_top' => 12,
            'margin_right' => 12,
            'margin_bottom' => 12,
            'margin_left' => 12,
            'watermark_type' => 'none',
            'elements' => [],
        ]);
    }

    /**
     * An uploaded file of this letterhead as a path on disk (mPDF and
     * PHPWord read files, not URLs), or null.
     */
    public function file(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        $file = Storage::disk(self::DISK)->path($path);

        return is_file($file) ? $file : null;
    }

    public function url(?string $path): ?string
    {
        return filled($path) ? Storage::disk(self::DISK)->url($path) : null;
    }

    /**
     * The elements a new letterhead starts with: reference number and date
     * top-left, and the page number at the bottom.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * The margins of the pages after the first, in mm. Top and bottom are
     * their own (the first page's when not set); left and right are always
     * the first page's — the PDF engine cannot vary them per page.
     *
     * @return array{top: float, right: float, bottom: float, left: float}
     */
    public function otherPagesMargins(): array
    {
        return [
            'top' => (float) ($this->other_margin_top ?? $this->margin_top),
            'right' => (float) $this->margin_right,
            'bottom' => (float) ($this->other_margin_bottom ?? $this->margin_bottom),
            'left' => (float) $this->margin_left,
        ];
    }

    public static function defaultElements(): array
    {
        return [
            ['type' => 'reference', 'page' => 'first', 'x' => 20, 'y' => 30, 'width' => 80, 'content' => null, 'font_size' => 11, 'bold' => true, 'align' => 'left', 'color' => '#111827'],
            ['type' => 'date', 'page' => 'first', 'x' => 20, 'y' => 36, 'width' => 80, 'content' => null, 'font_size' => 11, 'bold' => false, 'align' => 'left', 'color' => '#111827'],
            ['type' => 'page_number', 'page' => 'all', 'x' => 95, 'y' => 285, 'width' => 20, 'content' => null, 'font_size' => 9, 'bold' => false, 'align' => 'center', 'color' => '#6b7280'],
        ];
    }
}
