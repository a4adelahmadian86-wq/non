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

    public function test_multi_file_snapshot_rejects_oversized_json_payloads(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(str_repeat('x', CourseLabFileSet::MAX_JSON_BYTES + 1));
    }

    public function test_multi_file_snapshot_rejects_more_than_twenty_files(): void
    {
        $files = ['index.html' => '<h1>Project</h1>'];
        for ($i = 1; $i <= CourseLabFileSet::MAX_FILES; $i++) {
            $files["file-{$i}.txt"] = 'content';
        }

        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode($files, JSON_THROW_ON_ERROR));
    }

    public function test_multi_file_snapshot_rejects_unsupported_extensions(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode([
            'index.html' => '<h1>Project</h1>',
            'program.exe' => 'not enabled',
        ], JSON_THROW_ON_ERROR));
    }

    public function test_multi_file_snapshot_enforces_total_size_limit(): void
    {
        $files = ['index.html' => str_repeat('a', 45000)];
        foreach (['one.css', 'two.css', 'three.css', 'four.css'] as $name) {
            $files[$name] = str_repeat('b', 45000);
        }

        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(json_encode($files, JSON_THROW_ON_ERROR));
    }

    public function test_unknown_runtime_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(null, 'code', 'starter_files_json', 'node');
    }

    public function test_sql_runtime_accepts_sql_and_csv_files_with_main_sql_entrypoint(): void
    {
        $files = app(CourseLabFileSet::class)->normalize(json_encode([
            'main.sql' => 'CREATE TABLE learners (name TEXT);',
            'seed.csv' => "name\nAda\n",
            'notes.txt' => 'SQLite practice',
        ], JSON_THROW_ON_ERROR), '', 'starter_files_json', 'sql');

        $this->assertSame(['main.sql', 'seed.csv', 'notes.txt'], array_keys($files));
    }

    public function test_python_runtime_accepts_python_and_csv_files_with_main_py_entrypoint(): void
    {
        $files = app(CourseLabFileSet::class)->normalize(json_encode([
            'main.py' => 'print("hello")',
            'data.csv' => "name\nAda\n",
            'config.json' => '{"enabled": true}',
        ], JSON_THROW_ON_ERROR), '', 'starter_files_json', 'python');

        $this->assertSame(['main.py', 'data.csv', 'config.json'], array_keys($files));
    }

    public function test_legacy_source_still_obeys_the_per_file_size_limit(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseLabFileSet::class)->normalize(null, str_repeat('x', CourseLabFileSet::MAX_FILE_BYTES + 1));
    }

    public function test_legacy_source_is_mapped_to_the_runtime_specific_entrypoint(): void
    {
        $this->assertSame(
            ['main.py' => 'print("hello")'],
            app(CourseLabFileSet::class)->normalize(null, 'print("hello")', 'starter_files_json', 'python')
        );

        $this->assertSame(
            ['main.sql' => 'SELECT 1;'],
            app(CourseLabFileSet::class)->normalize(null, 'SELECT 1;', 'starter_files_json', 'sql')
        );
    }

    public function test_sql_and_python_runtimes_require_their_own_entrypoint(): void
    {
        try {
            app(CourseLabFileSet::class)->normalize(json_encode([
                'index.html' => '<h1>not a SQL entrypoint</h1>',
            ], JSON_THROW_ON_ERROR), '', 'starter_files_json', 'sql');
            $this->fail('A SQL activity without main.sql must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->expectException(ValidationException::class);
        app(CourseLabFileSet::class)->normalize(json_encode([
            'main.sql' => 'SELECT 1;',
        ], JSON_THROW_ON_ERROR), '', 'starter_files_json', 'python');
    }
}
