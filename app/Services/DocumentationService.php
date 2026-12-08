<?php

namespace App\Services;

use Carbon\Carbon;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * File-based documentation: Markdown files under /documentation/.
 *
 * A subfolder name is the category (documentation/events/how-to-create-an-event.md).
 * Optional front matter can override it:
 *
 * ---
 * category: Events
 * keywords: create event, venue
 * sort: 10
 * summary: Optional card summary
 * ---
 *
 * Lower `sort` values appear first inside a category (default 100).
 * New .md files appear on the next page load.
 */
class DocumentationService
{
    /**
     * Category slug => tone, in the same order as the admin sidebar menu.
     * The position in this list is the category rank. Unknown categories go last.
     *
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'dashboard' => 'indigo',
        'locations' => 'emerald',
        'events' => 'sky',
        'members' => 'amber',
        'activities' => 'violet',
        'vouchers' => 'rose',
        'merchants' => 'teal',
        'marketplace' => 'indigo',
        'point-system' => 'emerald',
        'lucky-draw' => 'sky',
        'news' => 'amber',
        'news-categories' => 'violet',
        'announcements' => 'rose',
        'backups' => 'teal',
        'settings' => 'indigo',
        'user-permissions' => 'emerald',
        'administrator-users' => 'sky',
        'api-documentation' => 'amber',
        'general' => 'slate',
    ];

    /**
     * Labels that title-casing the slug would get wrong.
     *
     * @var array<string, string>
     */
    private const LABEL_OVERRIDES = [
        'api-documentation' => 'API Documentation',
    ];

    private const TONE_PALETTE = ['indigo', 'emerald', 'sky', 'amber', 'violet', 'rose', 'teal'];

    private const IMAGE_TYPES = [
        'gif' => 'image/gif',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? base_path('documentation');
    }

    /**
     * @return array<string, string>
     */
    public static function imageTypes(): array
    {
        return self::IMAGE_TYPES;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDocuments(): array
    {
        $documents = [];

        foreach ($this->collectFiles() as $file) {
            $raw = @file_get_contents($file['path']);
            if (! is_string($raw)) {
                continue;
            }

            $parts = $this->splitFrontmatter($raw);
            $meta = $this->fileMeta($parts['body'], $file['filename']);
            $category = $this->category($file['relative'], $parts['meta']);
            $keywords = trim((string) ($parts['meta']['keywords'] ?? ''));
            $sort = $this->sortValue($parts['meta']['sort'] ?? null);

            if (! empty($parts['meta']['summary'])) {
                $meta['summary'] = $this->plainExcerpt((string) $parts['meta']['summary'], 180);
            }

            $search = strtolower(implode(' ', array_filter([
                $meta['title'],
                $meta['summary'],
                $file['filename'],
                $file['relative'],
                $category['label'],
                $category['slug'],
                $keywords,
            ])));
            $search = trim(preg_replace('/\s+/', ' ', $search) ?? $search);

            $updated = (int) @filemtime($file['path']);

            $documents[] = [
                'slug' => $file['slug'],
                'filename' => $file['filename'],
                'relative' => $file['relative'],
                'title' => $meta['title'],
                'summary' => $meta['summary'],
                'keywords' => $keywords,
                'sort' => $sort,
                'category' => $category['label'],
                'category_slug' => $category['slug'],
                'tone' => $this->categoryTone($category['slug']),
                'search' => $search,
                'updated_at' => $this->formatDate($updated),
                'href' => route('documentation.show', ['slug' => $file['slug']]),
            ];
        }

        usort($documents, fn (array $a, array $b): int => $this->compareDocuments($a, $b));

        return $documents;
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return list<array{slug: string, label: string, tone: string, count: int, documents: list<array<string, mixed>>}>
     */
    public function group(array $documents): array
    {
        $groups = [];

        foreach ($documents as $document) {
            $slug = (string) ($document['category_slug'] ?? '') ?: 'general';

            if (! isset($groups[$slug])) {
                $groups[$slug] = [
                    'slug' => $slug,
                    'label' => (string) ($document['category'] ?? 'General'),
                    'tone' => (string) ($document['tone'] ?? 'slate'),
                    'count' => 0,
                    'documents' => [],
                ];
            }

            $groups[$slug]['documents'][] = $document;
            $groups[$slug]['count']++;
        }

        foreach ($groups as $slug => $group) {
            usort(
                $groups[$slug]['documents'],
                fn (array $a, array $b): int => $this->compareDocuments($a, $b)
            );
        }

        uasort($groups, function (array $a, array $b): int {
            $rank = $this->categoryRank($a['slug']) <=> $this->categoryRank($b['slug']);

            return $rank !== 0 ? $rank : strcasecmp($a['label'], $b['label']);
        });

        return array_values($groups);
    }

    /**
     * Load one guide with rendered HTML, or null when the slug is unknown or unreadable.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $slug): ?array
    {
        $file = $this->findFile($slug);
        if ($file === null) {
            return null;
        }

        $raw = @file_get_contents($file['path']);
        if (! is_string($raw)) {
            return null;
        }

        $parts = $this->splitFrontmatter($raw);
        $meta = $this->fileMeta($parts['body'], $file['filename']);
        $body = preg_replace('/\A\s*#\s+[^\r\n]+(?:\r?\n)+/', '', $parts['body'], 1) ?? $parts['body'];
        $category = $this->category($file['relative'], $parts['meta']);
        $updated = (int) @filemtime($file['path']);

        return [
            'slug' => $file['slug'],
            'filename' => $file['filename'],
            'title' => $meta['title'],
            'html' => $this->toHtml($body, $file['slug']),
            'category' => $category['label'],
            'category_slug' => $category['slug'],
            'tone' => $this->categoryTone($category['slug']),
            'updated_at' => $this->formatDate($updated),
        ];
    }

    /**
     * Resolve a safe absolute image path beside the guide, or null if missing/unsafe.
     */
    public function resolveAsset(string $slug, string $file): ?string
    {
        $file = self::normalizeRelativePath($file);
        if ($file === '') {
            return null;
        }

        $doc = $this->findFile($slug);
        $root = $this->realRoot();
        if ($doc === null || $root === null) {
            return null;
        }

        $directory = dirname($doc['relative']);
        $base = $directory === '.' || $directory === ''
            ? $root
            : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $directory);

        $resolved = realpath($base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file));
        if ($resolved === false || ! is_file($resolved)) {
            return null;
        }

        if (! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        if (! isset(self::IMAGE_TYPES[strtolower((string) pathinfo($resolved, PATHINFO_EXTENSION))])) {
            return null;
        }

        return $resolved;
    }

    public function sanitizeSlug(?string $value): string
    {
        $slug = strtolower(trim((string) $value));
        $slug = preg_replace('/\.md$/i', '', $slug) ?? '';

        return preg_replace('/[^a-z0-9._-]/', '', $slug) ?? '';
    }

    public function sanitizeCategory(?string $value): string
    {
        $slug = strtolower(trim((string) $value));
        $slug = str_replace(['_', ' '], '-', $slug);
        $slug = preg_replace('/[^a-z0-9-]/', '', $slug) ?? '';
        $slug = trim(preg_replace('/-+/', '-', $slug) ?? '', '-');

        return $slug === '' ? 'all' : $slug;
    }

    public function sanitizeQuery(?string $value): string
    {
        $query = trim(strip_tags((string) $value));

        return mb_substr($query, 0, 120);
    }

    /**
     * Relative path with no traversal, no scheme and only safe characters. Empty when unsafe.
     */
    public static function normalizeRelativePath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1 || str_starts_with($path, '//')) {
            return '';
        }

        $parts = [];
        foreach (explode('/', ltrim($path, '/')) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return '';
            }
            $parts[] = $part;
        }

        $path = implode('/', $parts);
        if ($path === '' || preg_match('#^[a-zA-Z0-9][a-zA-Z0-9._/-]*$#', $path) !== 1) {
            return '';
        }

        return $path;
    }

    private function realRoot(): ?string
    {
        $root = realpath($this->root);

        return $root !== false && is_dir($root) ? $root : null;
    }

    /**
     * @return array{path: string, relative: string, filename: string, slug: string}|null
     */
    private function findFile(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if ($slug === '' || preg_match('/^[a-z0-9][a-z0-9._-]*$/', $slug) !== 1) {
            return null;
        }

        foreach ($this->collectFiles() as $file) {
            if ($file['slug'] === $slug) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @return list<array{path: string, relative: string, filename: string, slug: string}>
     */
    private function collectFiles(): array
    {
        $root = $this->realRoot();
        if ($root === null) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $prefix = $root.DIRECTORY_SEPARATOR;
        $files = [];

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $resolved = $file->getRealPath();
            if ($resolved === false || ! str_starts_with($resolved, $prefix)) {
                continue;
            }

            if (strtolower($file->getExtension()) !== 'md') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($resolved, strlen($prefix)));
            if ($relative === '' || str_contains($relative, '..')) {
                continue;
            }

            $filename = basename($relative);
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*\.md$/', $filename) !== 1) {
                continue;
            }

            $files[] = [
                'path' => $resolved,
                'relative' => $relative,
                'filename' => $filename,
                'slug' => '',
            ];
        }

        return $this->assignSlugs($files);
    }

    /**
     * Unique file names keep a short slug. Duplicates use the folder path.
     *
     * @param  list<array{path: string, relative: string, filename: string, slug: string}>  $files
     * @return list<array{path: string, relative: string, filename: string, slug: string}>
     */
    private function assignSlugs(array $files): array
    {
        $counts = [];
        foreach ($files as $file) {
            $base = strtolower((string) pathinfo($file['filename'], PATHINFO_FILENAME));
            $counts[$base] = ($counts[$base] ?? 0) + 1;
        }

        foreach ($files as $index => $file) {
            $base = strtolower((string) pathinfo($file['filename'], PATHINFO_FILENAME));

            if (($counts[$base] ?? 0) > 1) {
                $stem = strtolower((string) preg_replace('/\.md$/i', '', $file['relative']));
                $slug = preg_replace('/[^a-z0-9._-]/', '', str_replace('/', '--', $stem)) ?? '';
            } else {
                $slug = $base;
            }

            $files[$index]['slug'] = $slug;
        }

        return array_values(array_filter($files, fn (array $file): bool => $file['slug'] !== ''));
    }

    /**
     * @return array{meta: array<string, string>, body: string}
     */
    private function splitFrontmatter(string $raw): array
    {
        if (preg_match("/\A---\r?\n(.*?)\r?\n---\r?\n?(.*)\z/s", $raw, $matches) !== 1) {
            return ['meta' => [], 'body' => $raw];
        }

        $meta = [];
        foreach (preg_split("/\r\n|\n|\r/", $matches[1]) ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', trim($line), $pair) !== 1) {
                continue;
            }

            $meta[strtolower($pair[1])] = trim(trim($pair[2]), "\"'");
        }

        return ['meta' => $meta, 'body' => $matches[2]];
    }

    /**
     * @param  array<string, string>  $meta
     * @return array{slug: string, label: string}
     */
    private function category(string $relative, array $meta): array
    {
        $raw = trim((string) ($meta['category'] ?? ''));
        if ($raw === '') {
            $parts = explode('/', str_replace('\\', '/', $relative));
            $raw = count($parts) > 1 ? $parts[0] : 'general';
        }

        $slug = $this->sanitizeCategory($raw);
        if ($slug === 'all') {
            $slug = 'general';
        }

        return [
            'slug' => $slug,
            'label' => self::LABEL_OVERRIDES[$slug] ?? ucwords(str_replace('-', ' ', $slug)),
        ];
    }

    private function categoryTone(string $slug): string
    {
        if (isset(self::CATEGORIES[$slug])) {
            return self::CATEGORIES[$slug];
        }

        return self::TONE_PALETTE[abs(crc32($slug)) % count(self::TONE_PALETTE)];
    }

    private function categoryRank(string $slug): int
    {
        $position = array_search($slug, array_keys(self::CATEGORIES), true);

        // "general" sits last among known categories; unknown ones sit before it.
        if ($slug === 'general') {
            return 1000;
        }

        return $position === false ? 500 : (int) $position;
    }

    private function sortValue(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 100;
        }

        $value = trim((string) $raw);

        return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : 100;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function compareDocuments(array $a, array $b): int
    {
        $sort = ((int) ($a['sort'] ?? 100)) <=> ((int) ($b['sort'] ?? 100));

        return $sort !== 0 ? $sort : strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
    }

    /**
     * @return array{title: string, summary: string}
     */
    private function fileMeta(string $raw, string $filename): array
    {
        $title = '';
        $summary = '';

        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if ($title === '' && preg_match('/^#\s+(.+)$/', $trimmed, $matches) === 1) {
                $title = trim($matches[1]);

                continue;
            }

            if ($trimmed[0] === '#' || str_starts_with($trimmed, '```') || str_starts_with($trimmed, '---')) {
                if ($title !== '' && $summary !== '') {
                    break;
                }

                continue;
            }

            if ($title === '') {
                $title = $this->titleFromFilename($filename);
            }

            if ($summary === '') {
                $summary = $this->plainExcerpt($trimmed);
                break;
            }
        }

        return [
            'title' => $title !== '' ? $title : $this->titleFromFilename($filename),
            'summary' => $summary,
        ];
    }

    private function titleFromFilename(string $filename): string
    {
        $base = (string) preg_replace('/\.md$/i', '', $filename);
        $base = str_replace(['-', '_', '.'], ' ', $base);

        return ucwords(trim(preg_replace('/\s+/', ' ', $base) ?? $base));
    }

    private function plainExcerpt(string $text, int $max = 160): string
    {
        $text = preg_replace('/[`*_>#\[\]\(\)!]/', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/', ' ', trim($text)) ?? $text);

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    private function formatDate(int $timestamp): string
    {
        return $timestamp > 0 ? Carbon::createFromTimestamp($timestamp)->format('j M Y') : '';
    }

    private function toHtml(string $markdown, string $slug): string
    {
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br />\n"],
        ]);

        return $this->rewriteImageSources($converter->convert($markdown)->getContent(), $slug);
    }

    /**
     * Relative image paths are resolved beside the guide and served by the asset route.
     */
    private function rewriteImageSources(string $html, string $slug): string
    {
        $rewritten = preg_replace_callback(
            '/<img\b[^>]*\bsrc=(["\'])([^"\']+)\1/i',
            function (array $matches) use ($slug): string {
                $src = html_entity_decode($matches[2], ENT_QUOTES, 'UTF-8');
                $file = self::normalizeRelativePath($src);

                if ($file === '' || $this->resolveAsset($slug, $file) === null) {
                    return $matches[0];
                }

                $url = route('documentation.asset', ['doc' => $slug, 'file' => $file]);

                return str_replace($matches[2], e($url), $matches[0]);
            },
            $html
        );

        return is_string($rewritten) ? $rewritten : $html;
    }
}
