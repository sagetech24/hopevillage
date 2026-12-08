<?php

namespace Tests\Feature;

use App\Services\DocumentationService;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;

class DocumentationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->root = sys_get_temp_dir().'/hv-docs-'.uniqid('', true);
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->root.'/events/images');
        $files->ensureDirectoryExists($this->root.'/members');

        $files->put($this->root.'/events/how-to-create-event.md', <<<'MD'
---
category: Events
keywords: create, venue
sort: 20
---

# How to Create an Event

Open the menu and pick **Locations**.

![Form](images/form.png)

| Field | Required |
|-------|----------|
| Title | Yes |
MD);
        $files->put($this->root.'/events/how-to-edit-event.md', <<<'MD'
---
sort: 5
---

# How to Edit an Event

Change the details.
MD);
        $files->put($this->root.'/members/how-to-search-members.md', <<<'MD'
---
category: Point System
---

# How to Search Members

Use the search box. <script>alert(1)</script>
MD);
        $files->put($this->root.'/events/images/form.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
        ));
        $files->put($this->root.'/events/images/secret.txt', 'not an image');
        $files->put($this->root.'/secret.md.bak', 'nope');

        $this->app->instance(DocumentationService::class, new DocumentationService($this->root));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_guests_can_open_the_documentation_index(): void
    {
        $this->get('/documentation')
            ->assertOk()
            ->assertSee('How to Create an Event')
            ->assertSee('How to Edit an Event')
            ->assertSee('How to Search Members')
            ->assertSee('Point System');
    }

    public function test_guests_can_open_a_guide_with_rendered_markdown(): void
    {
        $response = $this->get('/documentation/how-to-create-event');

        $response->assertOk()
            ->assertSee('<strong>Locations</strong>', false)
            ->assertSee('<table>', false)
            ->assertSee('/documentation/asset/how-to-create-event?file=images%2Fform.png', false);
    }

    public function test_guide_html_is_sanitised(): void
    {
        $this->get('/documentation/how-to-search-members')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_unknown_guide_returns_404_with_link_back(): void
    {
        $this->get('/documentation/does-not-exist')
            ->assertNotFound()
            ->assertSee('could not be found');
    }

    public function test_category_comes_from_front_matter_then_folder(): void
    {
        $service = new DocumentationService($this->root);
        $bySlug = collect($service->listDocuments())->keyBy('slug');

        $this->assertSame('events', $bySlug['how-to-create-event']['category_slug']);
        $this->assertSame('events', $bySlug['how-to-edit-event']['category_slug']);
        $this->assertSame('point-system', $bySlug['how-to-search-members']['category_slug']);
        $this->assertSame('Point System', $bySlug['how-to-search-members']['category']);
    }

    public function test_guides_sort_by_sort_value_inside_categories_and_categories_follow_sidebar_order(): void
    {
        $service = new DocumentationService($this->root);
        $groups = $service->group($service->listDocuments());

        $this->assertSame(['events', 'point-system'], array_column($groups, 'slug'));
        $this->assertSame(
            ['how-to-edit-event', 'how-to-create-event'],
            array_column($groups[0]['documents'], 'slug')
        );
    }

    public function test_only_markdown_files_are_listed(): void
    {
        $service = new DocumentationService($this->root);

        $this->assertCount(3, $service->listDocuments());
    }

    public function test_asset_route_serves_images_beside_the_guide(): void
    {
        $this->get('/documentation/asset/how-to-create-event?file=images/form.png')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_asset_route_blocks_traversal_absolute_paths_and_non_images(): void
    {
        $this->get('/documentation/asset/how-to-create-event?file=../members/how-to-search-members.md')->assertNotFound();
        $this->get('/documentation/asset/how-to-create-event?file=..%2F..%2Fetc%2Fpasswd')->assertNotFound();
        $this->get('/documentation/asset/how-to-create-event?file=/etc/passwd')->assertNotFound();
        $this->get('/documentation/asset/how-to-create-event?file=images/secret.txt')->assertNotFound();
        $this->get('/documentation/asset/how-to-create-event?file=')->assertNotFound();
        $this->get('/documentation/asset/unknown-guide?file=images/form.png')->assertNotFound();
    }

    public function test_query_and_category_params_are_sanitised(): void
    {
        $this->get('/documentation?q='.urlencode('<b>x</b>').'&category=not-a-category')
            ->assertOk()
            ->assertSee('data-initial-category="all"', false)
            ->assertDontSee('<b>x</b>', false);

        $this->get('/documentation?category=events')
            ->assertOk()
            ->assertSee('data-initial-category="events"', false);

        $service = new DocumentationService($this->root);
        $this->assertSame(120, mb_strlen($service->sanitizeQuery(str_repeat('a', 300))));
    }

    public function test_guide_back_link_keeps_category_and_search(): void
    {
        $this->get('/documentation/how-to-create-event?q=venue')
            ->assertOk()
            ->assertSee('category=events', false)
            ->assertSee('q=venue', false);
    }
}
