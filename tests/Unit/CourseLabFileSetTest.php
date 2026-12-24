<?php

namespace Tests\Unit;

use App\Services\CourseLabFileSet;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CourseLabFileSetTest extends TestCase
{
    public function test_legacy_single_html_is_normalized_to_index_file(): void
    {
        $files = app(CourseLabFileSet::class)->normalize(null, '<h1>Legacy</h1>');

        $this->assertSame(['index.html' => '<h1>Legacy</h1>'], $files);
    }

    public function test_multi_file_snapshot_accepts_html_css_and_javascript(): void
    {
        $files = app(CourseLabFileSet::class)->normalize(json_encode([
            'index.html' => '<link rel="stylesheet" href="styles.css"><script src="app.js"></script>',
            'styles.css' => 'h1 { color: navy; }',
            'app.js' => 'document.title = "Lab";',
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(['index.html', 'styles.css', 'app.js'], array_keys($files));
    }

    public function test_multi_file_snapshot_rejects_path_traversal_and_nested_paths(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode([
            'index.html' => '<h1>Safe</h1>',
            '../app.js' => 'alert(1);',
        ], JSON_THROW_ON_ERROR));
    }

    public function test_multi_file_snapshot_requires_index_html(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode([
            'main.js' => 'console.log("missing entrypoint");',
        ], JSON_THROW_ON_ERROR));
    }

    public function test_multi_file_snapshot_enforces_per_file_and_total_size_limits(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode([
            'index.html' => str_repeat('a', CourseLabFileSet::MAX_FILE_BYTES + 1),
        ], JSON_THROW_ON_ERROR));
    }

    public function test_multi_file_snapshot_rejects_case_insensitive_duplicate_names(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode([
            'index.html' => '<h1>One</h1>',
            'INDEX.HTML' => '<h1>Two</h1>',
        ], JSON_THROW_ON_ERROR));
    }

    public function test_multi_file_snapshot_requires_canonical_index_html_filename(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode([
            'INDEX.HTML' => '<h1>Wrong casing</h1>',
        ], JSON_THROW_ON_ERROR));
    }
}
