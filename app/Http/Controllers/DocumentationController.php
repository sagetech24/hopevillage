<?php

namespace App\Http\Controllers;

use App\Services\DocumentationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DocumentationController extends Controller
{
    public function __construct(private readonly DocumentationService $documentation) {}

    public function index(Request $request): View
    {
        $documents = $this->documentation->listDocuments();
        $groups = $this->documentation->group($documents);

        $known = array_column($groups, 'slug');
        $category = $this->documentation->sanitizeCategory($request->query('category'));
        if ($category !== 'all' && ! in_array($category, $known, true)) {
            $category = 'all';
        }

        return view('documentation.index', [
            'documents' => $documents,
            'groups' => $groups,
            'query' => $this->documentation->sanitizeQuery($request->query('q')),
            'category' => $category,
        ]);
    }

    public function show(Request $request, string $slug): View|Response
    {
        $doc = $this->documentation->find($this->documentation->sanitizeSlug($slug));

        if ($doc === null) {
            return response()->view('documentation.not-found', [], 404);
        }

        $backArgs = ['category' => $doc['category_slug']];
        $query = $this->documentation->sanitizeQuery($request->query('q'));
        if ($query !== '') {
            $backArgs['q'] = $query;
        }

        return view('documentation.show', [
            'doc' => $doc,
            'listHref' => route('documentation.index', $backArgs),
        ]);
    }

    public function asset(Request $request, string $doc): BinaryFileResponse
    {
        $path = $this->documentation->resolveAsset(
            $this->documentation->sanitizeSlug($doc),
            DocumentationService::normalizeRelativePath(rawurldecode((string) $request->query('file', '')))
        );

        abort_if($path === null, 404);

        $type = DocumentationService::imageTypes()[strtolower((string) pathinfo($path, PATHINFO_EXTENSION))]
            ?? 'application/octet-stream';

        return response()->file($path, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
