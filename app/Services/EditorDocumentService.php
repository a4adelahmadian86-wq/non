<?php

namespace App\Services;

use App\Models\FarastDocument;
use App\Models\FarastProject;
use App\Models\TypingDocument;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class EditorDocumentService
{
    public function __construct(private DatabaseManager $db) {}

    public function save(
        TypingDocument $legacy,
        string $html,
        ?string $title = null,
        ?int $expectedRevision = null,
        string $source = 'editor',
        ?array $pageSettings = null,
        ?array $documentModel = null,
    ): array {
        $safeHtml = $this->sanitizeHtml($html);
        $normalizedSettings = $this->normalizePageSettings($pageSettings ?: (($documentModel['settings'] ?? null) ?: $this->defaultPageSettings()));
        $model = $documentModel ? $this->sanitizeDocumentModel($documentModel) : $this->normalizeHtml($safeHtml);
        $safeHtml = $this->documentModelToHtml($model);
        $model['settings'] = $normalizedSettings;
        $now = now();

        return $this->db->transaction(function () use ($legacy, $safeHtml, $model, $title, $expectedRevision, $source, $normalizedSettings, $now) {
            $document = $legacy->farast_document_id
                ? FarastDocument::whereKey($legacy->farast_document_id)->where('user_id', $legacy->user_id)->lockForUpdate()->first()
                : null;

            if (
                $document
                && $document->project_id !== null
                && $legacy->project_id !== null
                && (int) $document->project_id !== (int) $legacy->project_id
            ) {
                throw new \RuntimeException('document_project_mismatch');
            }

            $documentProjectId = $document?->project_id ?? $legacy->project_id;
            $this->assertProjectOwnership($documentProjectId, (int) $legacy->user_id);

            if (! $document) {
                $document = FarastDocument::create([
                    'user_id' => $legacy->user_id,
                    'project_id' => $documentProjectId,
                    'title' => $title ?: $legacy->title ?: 'سند جدید',
                    'content' => $safeHtml,
                    'content_json' => $model,
                    'document_format' => 'farast-v1',
                    'page_settings' => $normalizedSettings,
                    'revision' => 0,
                    'last_saved_at' => $now,
                    'status' => $legacy->status === 'trashed' ? 'trashed' : 'active',
                ]);
                $legacy->forceFill(['farast_document_id' => $document->id])->saveQuietly();
            }

            if ($expectedRevision !== null && $expectedRevision !== (int) $document->revision) {
                return [
                    'ok' => false,
                    'conflict' => true,
                    'revision' => (int) $document->revision,
                    'document_id' => $document->id,
                    'content' => $document->content,
                ];
            }

            $nextRevision = (int) $document->revision + 1;
            $document->fill([
                'project_id' => $documentProjectId,
                'title' => $title ?: $document->title,
                'content' => $safeHtml,
                'content_json' => $model,
                'page_settings' => $normalizedSettings ?: ($document->page_settings ?: $this->defaultPageSettings()),
                'revision' => $nextRevision,
                'last_saved_at' => $now,
            ])->save();

            if ($nextRevision === 1 || $source !== 'autosave') {
                $document->versions()->create([
                    'user_id' => $legacy->user_id,
                    'content' => $safeHtml,
                    'label' => $source === 'ai' ? 'تغییر هوش مصنوعی' : ($source === 'manual' ? 'ذخیره دستی' : 'نسخه '.$nextRevision),
                ]);
            }

            $plain = $model['plain_text'] ?? '';
            $legacy->update([
                'content' => $safeHtml,
                'title' => $title ?: $legacy->title,
                'word_count' => $this->wordCount($plain),
            ]);

            return [
                'ok' => true,
                'conflict' => false,
                'document_id' => $document->id,
                'revision' => $nextRevision,
                'saved_at' => $now->toIso8601String(),
                'page_settings' => $document->page_settings,
                'word_count' => $this->wordCount($plain),
            ];
        }, 3);
    }

    public function saveCanonicalModel(FarastDocument $document, array $model, string $source = 'tool', ?int $expectedRevision = null): array
    {
        $legacy = TypingDocument::where('farast_document_id', $document->id)
            ->where('user_id', $document->user_id)
            ->first();

        if (!$legacy) {
            throw new \RuntimeException('legacy_document_not_found');
        }

        if (
            $document->project_id !== null
            && $legacy->project_id !== null
            && (int) $document->project_id !== (int) $legacy->project_id
        ) {
            throw new \RuntimeException('document_project_mismatch');
        }

        $documentProjectId = $document->project_id ?? $legacy->project_id;
        $this->assertProjectOwnership($documentProjectId, (int) $legacy->user_id);

        $normalized = $this->sanitizeDocumentModel($model);
        $settings = $this->normalizePageSettings($normalized['settings'] ?? $document->page_settings);
        $normalized['settings'] = $settings;
        $html = $this->documentModelToHtml($normalized);

        return $this->db->transaction(function () use ($document, $legacy, $normalized, $settings, $html, $source, $expectedRevision, $documentProjectId) {
            $locked = FarastDocument::whereKey($document->id)
                ->where('user_id', $document->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($expectedRevision !== null && (int) $locked->revision !== $expectedRevision) {
                throw new \RuntimeException('document_revision_conflict');
            }

            if (
                $locked->project_id !== null
                && $documentProjectId !== null
                && (int) $locked->project_id !== (int) $documentProjectId
            ) {
                throw new \RuntimeException('document_project_mismatch');
            }

            $nextRevision = (int) $locked->revision + 1;
            $locked->fill([
                'project_id' => $locked->project_id ?? $documentProjectId,
                'content' => $html,
                'content_json' => $normalized,
                'page_settings' => $settings,
                'revision' => $nextRevision,
                'last_saved_at' => now(),
            ])->save();

            $locked->versions()->create([
                'user_id' => $legacy->user_id,
                'content' => $html,
                'content_json' => $normalized,
                'label' => $source === 'ai-agent' ? 'اجرای عامل هوشمند' : 'تغییر هسته سند',
            ]);

            $legacy->update([
                'content' => $html,
                'word_count' => $this->wordCount($normalized['plain_text'] ?? ''),
            ]);

            return [
                'ok' => true,
                'document_id' => $locked->id,
                'revision' => $nextRevision,
                'saved_at' => now()->toIso8601String(),
                'document_model' => $normalized,
                'page_settings' => $settings,
            ];
        }, 3);
    }

    public function loadForLegacy(TypingDocument $legacy): array
    {
        if (! $legacy->farast_document_id) {
            return [
                'html' => $legacy->content ?: '<p><br></p>',
                'revision' => 0,
                'document_model' => $this->normalizeHtml($legacy->content ?: '<p><br></p>'),
                'page_settings' => $this->defaultPageSettings(),
            ];
        }

        $document = FarastDocument::whereKey($legacy->farast_document_id)
            ->where('user_id', $legacy->user_id)
            ->first();

        return [
            'html' => $document?->content ?: ($legacy->content ?: '<p><br></p>'),
            'revision' => (int) ($document?->revision ?? 0),
            'document_model' => $document?->content_json ?: $this->normalizeHtml($document?->content ?: $legacy->content ?: '<p><br></p>'),
            'page_settings' => $document?->page_settings ?: $this->defaultPageSettings(),
        ];
    }

    private function assertProjectOwnership(?int $projectId, int $userId): void
    {
        if ($projectId === null) {
            return;
        }

        if (! FarastProject::query()->whereKey($projectId)->where('user_id', $userId)->exists()) {
            throw new \RuntimeException('document_project_owner_mismatch');
        }
    }

    public function normalizePageSettings(?array $settings): array
    {
        $defaults = $this->defaultPageSettings();
        $paper = strtoupper((string) ($settings['paper'] ?? $defaults['paper']));
        $orientation = (string) ($settings['orientation'] ?? $defaults['orientation']);
        $direction = (string) ($settings['direction'] ?? $defaults['direction']);
        return [
            'paper' => in_array($paper, ['A4', 'A5', 'LETTER'], true) ? ($paper === 'LETTER' ? 'Letter' : $paper) : 'A4',
            'orientation' => in_array($orientation, ['portrait', 'landscape'], true) ? $orientation : 'portrait',
            'margin_top' => max(5, min(60, (float) ($settings['margin_top'] ?? $defaults['margin_top']))),
            'margin_right' => max(5, min(60, (float) ($settings['margin_right'] ?? $defaults['margin_right']))),
            'margin_bottom' => max(5, min(60, (float) ($settings['margin_bottom'] ?? $defaults['margin_bottom']))),
            'margin_left' => max(5, min(60, (float) ($settings['margin_left'] ?? $defaults['margin_left']))),
            'header_distance' => max(0, min(40, (float) ($settings['header_distance'] ?? $defaults['header_distance']))),
            'footer_distance' => max(0, min(40, (float) ($settings['footer_distance'] ?? $defaults['footer_distance']))),
            'direction' => $direction === 'ltr' ? 'ltr' : 'rtl',
            'font_family' => mb_substr(trim((string) ($settings['font_family'] ?? $defaults['font_family'])), 0, 120) ?: $defaults['font_family'],
            'font_size' => max(8, min(72, (int) ($settings['font_size'] ?? $defaults['font_size']))),
            'header' => mb_substr((string) ($settings['header'] ?? ''), 0, 1000),
            'footer' => mb_substr((string) ($settings['footer'] ?? ''), 0, 1000),
            'pageColor' => mb_substr((string) ($settings['pageColor'] ?? $settings['page_color'] ?? ''), 0, 40),
            'border' => (bool) ($settings['border'] ?? false),
        ];
    }

    public function defaultPageSettings(): array
    {
        return [
            'paper' => 'A4',
            'orientation' => 'portrait',
            'margin_top' => 25,
            'margin_right' => 25,
            'margin_bottom' => 25,
            'margin_left' => 25,
            'header_distance' => 12,
            'footer_distance' => 12,
            'direction' => 'rtl',
            'font_family' => 'B Nazanin',
            'font_size' => 16,
            'pageColor' => '#ffffff',
            'border' => true,
        ];
    }

    public function sanitizeHtml(string $html): string
    {
        $html = trim($html);
        if ($html === '') return '<p><br></p>';
        $dom = new \DOMDocument('1.0', 'UTF-8');
        @$dom->loadHTML('<?xml encoding="UTF-8"><div id="farast-root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        $root = $dom->getElementById('farast-root');
        if (!$root) return '<p><br></p>';

        $allowedTags = ['div','p','br','span','strong','b','em','i','u','s','strike','sub','sup','h1','h2','h3','h4','h5','h6','blockquote','ul','ol','li','table','thead','tbody','tfoot','tr','th','td','img','a','hr'];
        $allowedAttrs = ['id','class','style','dir','title','alt','width','height','colspan','rowspan','href','target','rel','src'];
        $allowedStyleProperties = [
            'text-align','color','background-color','font-family','font-size','font-weight','font-style',
            'text-decoration','line-height','direction','margin','margin-top','margin-right','margin-bottom',
            'margin-left','margin-inline-start','margin-inline-end','padding','padding-top','padding-right','padding-bottom','padding-left','width',
            'height','min-width','max-width','border','border-width','border-style','border-color',
            'border-collapse','vertical-align','white-space','page-break-before','page-break-after',
        ];
        $safeUrl = static function (string $value, string $attribute): bool {
            $value = trim($value);
            if ($value === '') return true;
            $compact = preg_replace('/[\\x00-\\x20\\x7f]+/u', '', $value) ?? '';
            if ($compact === '' || preg_match('~^(?:[/\\\\]{2}|\\\\)~', $compact)) return false;
            if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $compact, $match)) {
                $scheme = strtolower($match[1]);
                if ($attribute === 'href') return in_array($scheme, ['http','https','mailto','tel'], true);
                if (in_array($scheme, ['http','https'], true)) return true;
                return $attribute === 'src'
                    && preg_match('~^data:image/(?:png|jpeg|gif|webp);base64,[a-z0-9+/=]+$~i', $compact) === 1;
            }
            return true;
        };

        $walk = function (\DOMNode $node) use (&$walk, $allowedTags, $allowedAttrs, $allowedStyleProperties, $safeUrl): void {
            for ($child = $node->firstChild; $child; ) {
                $next = $child->nextSibling;
                if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction || $child instanceof \DOMCdataSection) {
                    // Comments/PIs/CDATA have no rendering value in a document and are
                    // a classic parser-differential breakout route; drop them outright.
                    $node->removeChild($child);
                    $child = $next;
                    continue;
                }
                if ($child instanceof \DOMElement) {
                    $tag = strtolower($child->tagName);
                    if (!in_array($tag, $allowedTags, true)) {
                        $node->removeChild($child);
                        $child = $next;
                        continue;
                    }
                    foreach (iterator_to_array($child->attributes) as $attr) {
                        $name = strtolower($attr->name);
                        $value = trim($attr->value);
                        if (!in_array($name, $allowedAttrs, true) || str_starts_with($name, 'on')) {
                            $child->removeAttribute($attr->name);
                            continue;
                        }
                        if (in_array($name, ['href','src'], true) && !$safeUrl($value, $name)) {
                            $child->removeAttribute($attr->name);
                            continue;
                        }
                        if ($name === 'style') {
                            $declarations = [];
                            foreach (explode(';', $value) as $declaration) {
                                if (!str_contains($declaration, ':')) continue;
                                [$property, $styleValue] = array_map('trim', explode(':', $declaration, 2));
                                $property = strtolower($property);
                                if (!in_array($property, $allowedStyleProperties, true) || $styleValue === '') continue;
                                if (preg_match('/(?:url\\s*\\(|expression\\s*\\(|@import|behavior\\s*:|-moz-binding|javascript:|vbscript:|data:|[<>])/iu', $styleValue)) continue;
                                $declarations[] = $property.':'.$styleValue;
                            }
                            if ($declarations) $child->setAttribute('style', implode(';', $declarations));
                            else $child->removeAttribute('style');
                        }
                    }
                    if ($tag === 'a' && $child->hasAttribute('target')) $child->setAttribute('rel', 'noopener noreferrer');
                    $walk($child);
                }
                $child = $next;
            }
        };
        $walk($root);
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) $out .= $dom->saveHTML($child);
        return $out !== '' ? $out : '<p><br></p>';
    }

    public function normalizeHtml(string $html): array
    {
        $safe = $this->sanitizeHtml($html);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        @$dom->loadHTML('<?xml encoding="UTF-8"><div id="farast-normalize-root">'.$safe.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        $root = $dom->getElementById('farast-normalize-root');
        $blocks = [];

        if ($root) {
            foreach ($root->childNodes as $node) {
                if (!$node instanceof \DOMElement) continue;
                $tag = strtolower($node->tagName);
                $type = $tag === 'blockquote' ? 'quote'
                    : ($tag === 'table' ? 'table'
                    : (($tag === 'ul' || $tag === 'ol') ? 'list'
                    : ($tag === 'hr' ? 'divider'
                    : ($tag === 'div' && $node->hasAttribute('data-page-break') ? 'page_break'
                    : (preg_match('/^h[1-6]$/', $tag) ? 'heading' : 'paragraph')))));
                $block = ['id' => (string) Str::uuid(), 'type' => $type, 'html' => $dom->saveHTML($node)];
                if ($type === 'heading') $block['level'] = (int) substr($tag, 1);
                $blocks[] = $block;
            }
        }

        return $this->sanitizeDocumentModel([
            'schema' => 1,
            'type' => 'document',
            'direction' => 'rtl',
            'settings' => $this->defaultPageSettings(),
            'sections' => [[
                'id' => 'section-1',
                'settings' => [],
                'header' => ['blocks' => []],
                'footer' => ['blocks' => []],
                'blocks' => $blocks,
                'footnotes' => [],
            ]],
            'comments' => [],
            'reviewChanges' => [],
            'bookmarks' => [],
            'resources' => [],
            'fields' => [],
        ]);
    }

    private const CURRENT_SCHEMA = 3;

    private function sanitizeDocumentModel(array $model): array
    {
        $schema = (int) ($model['schema'] ?? $model['schemaVersion'] ?? 1);

        if ($schema < self::CURRENT_SCHEMA) {
            $model = $this->migrateDocumentModel($model, $schema);
        }

        $model['schema'] = self::CURRENT_SCHEMA;
        $model['type'] = 'document';
        $model['id'] = is_string($model['id'] ?? null) && $model['id'] !== '' ? $model['id'] : (string) Str::uuid();
        $model['title'] = mb_substr((string) ($model['title'] ?? ''), 0, 255);
        $model['language'] = mb_substr((string) ($model['language'] ?? 'fa'), 0, 32) ?: 'fa';
        $model['direction'] = (($model['direction'] ?? 'rtl') === 'ltr') ? 'ltr' : 'rtl';
        $model['metadata'] = is_array($model['metadata'] ?? null) ? $model['metadata'] : [];
        $model['settings'] = is_array($model['settings'] ?? null) ? $this->normalizePageSettings($model['settings']) : $this->defaultPageSettings();

        $sections = [];
        foreach (($model['sections'] ?? []) as $section) {
            if (!is_array($section)) continue;
            $section['id'] = is_string($section['id'] ?? null) && $section['id'] !== '' ? $section['id'] : (string) Str::uuid();
            $section['settings'] = is_array($section['settings'] ?? null) ? array_intersect_key($section['settings'], $this->defaultPageSettings()) : [];
            $section['header'] = is_array($section['header'] ?? null) ? $section['header'] : ['blocks' => []];
            $section['footer'] = is_array($section['footer'] ?? null) ? $section['footer'] : ['blocks' => []];
            $blocks = [];
            foreach (($section['blocks'] ?? []) as $block) {
                $normalized = $this->sanitizeBlock(is_array($block) ? $block : []);
                if ($normalized) $blocks[] = $normalized;
            }
            $section['blocks'] = $blocks;
            $section['footnotes'] = is_array($section['footnotes'] ?? null) ? array_values($section['footnotes']) : [];
            $sections[] = $section;
        }

        if (!$sections) {
            $sections = [[
                'id' => 'section-1',
                'settings' => [],
                'header' => ['blocks' => []],
                'footer' => ['blocks' => []],
                'blocks' => [[
                    'id' => (string) Str::uuid(),
                    'type' => 'paragraph',
                    'runs' => [['text' => '']],
                ]],
                'footnotes' => [],
            ]];
        }

        $model['sections'] = array_values($sections);
        $model['comments'] = $this->sanitizeComments($model['comments'] ?? []);
        $model['reviewChanges'] = $this->sanitizeReviewChanges($model['reviewChanges'] ?? ($model['review'] ?? []));
        $model['review'] = $model['reviewChanges']; // compatibility alias for older clients
        $model['bookmarks'] = $this->sanitizeBookmarks($model['bookmarks'] ?? []);
        $model['resources'] = $this->sanitizeResources($model['resources'] ?? []);
        $model['fields'] = $this->sanitizeFields($model['fields'] ?? []);
        $model['plain_text'] = $this->plainTextFromModel($model);
        $model['stats'] = [
            'words' => $this->wordCount($model['plain_text']),
            'characters' => mb_strlen($model['plain_text']),
        ];

        return $model;
    }

    private function sanitizeBlock(array $block): ?array
    {
        $type = (string) ($block['type'] ?? 'paragraph');
        $allowed = ['paragraph','heading','list','list_item','quote','table','image','page_break','divider'];
        if (!in_array($type, $allowed, true)) return null;

        $normalized = [
            'id' => is_string($block['id'] ?? null) && $block['id'] !== '' ? $block['id'] : (string) Str::uuid(),
            'type' => $type,
        ];

        if ($type === 'heading') {
            $normalized['level'] = max(1, min(6, (int) ($block['level'] ?? 2)));
        }

        if ($type === 'page_break' || $type === 'divider') {
            return $normalized;
        }

        if ($type === 'list') {
            $normalized['ordered'] = (bool) ($block['ordered'] ?? false);
            $normalized['items'] = [];
            foreach (($block['items'] ?? []) as $item) {
                if (!is_array($item)) continue;
                $normalized['items'][] = [
                    'id' => is_string($item['id'] ?? null) && $item['id'] !== '' ? $item['id'] : (string) Str::uuid(),
                    'level' => max(0, min(8, (int) ($item['level'] ?? 0))),
                    'runs' => $this->sanitizeRuns($item['runs'] ?? []),
                ];
            }
            return $normalized;
        }

        if ($type === 'table') {
            $rows = [];
            foreach (($block['rows'] ?? []) as $row) {
                if (!is_array($row)) continue;
                $cells = [];
                foreach (($row['cells'] ?? []) as $cell) {
                    if (!is_array($cell)) continue;
                    $cells[] = [
                        'id' => is_string($cell['id'] ?? null) && $cell['id'] !== '' ? $cell['id'] : (string) Str::uuid(),
                        'rowSpan' => max(1, (int) ($cell['rowSpan'] ?? 1)),
                        'colSpan' => max(1, (int) ($cell['colSpan'] ?? 1)),
                        'runs' => $this->sanitizeRuns($cell['runs'] ?? []),
                    ];
                }
                $rows[] = ['id' => is_string($row['id'] ?? null) && $row['id'] !== '' ? $row['id'] : (string) Str::uuid(), 'header' => (bool) ($row['header'] ?? false), 'cells' => $cells];
            }
            $normalized['rows'] = $rows;
            return $normalized;
        }

        if ($type === 'image') {
            $normalized['resourceId'] = isset($block['resourceId']) ? mb_substr((string) $block['resourceId'], 0, 120) : null;
            $normalized['width'] = max(1, (int) ($block['width'] ?? 0));
            $normalized['height'] = max(1, (int) ($block['height'] ?? 0));
            $normalized['alt'] = mb_substr((string) ($block['alt'] ?? ''), 0, 1000);
            $alignment = (string) ($block['alignment'] ?? 'center');
            $normalized['alignment'] = in_array($alignment, ['left','center','right'], true) ? $alignment : 'center';
            $wrapping = (string) ($block['wrapping'] ?? 'inline');
            $normalized['wrapping'] = in_array($wrapping, ['inline','square','tight','top-bottom','behind','in-front'], true) ? $wrapping : 'inline';
            $normalized['metadata'] = is_array($block['metadata'] ?? null) ? $block['metadata'] : [];
            return $normalized;
        }

        foreach (['alignment','direction'] as $key) {
            if (isset($block[$key]) && in_array($block[$key], $key === 'alignment' ? ['left','center','right','justify'] : ['rtl','ltr'], true)) {
                $normalized[$key] = $block[$key];
            }
        }
        if (isset($block['lineHeight']) && is_scalar($block['lineHeight'])) $normalized['lineHeight'] = mb_substr((string) $block['lineHeight'], 0, 32);
        if (isset($block['paragraphSpacing'])) $normalized['paragraphSpacing'] = max(0, min(200, (int) $block['paragraphSpacing']));
        if (isset($block['indent'])) $normalized['indent'] = max(0, min(12, (int) $block['indent']));
        foreach (['keepWithNext','keepTogether','pageBreakBefore','pageBreakAfter'] as $layoutFlag) if (array_key_exists($layoutFlag, $block)) $normalized[$layoutFlag] = (bool) $block[$layoutFlag];
        foreach (['widows','orphans'] as $layoutCount) if (isset($block[$layoutCount])) $normalized[$layoutCount] = max(1, min(10, (int) $block[$layoutCount]));
        $normalized['runs'] = $this->sanitizeRuns($block['runs'] ?? []);
        if (!$normalized['runs']) {
            $legacyHtml = (string) ($block['html'] ?? '');
            if ($legacyHtml !== '') {
                $normalized['runs'] = $this->runsFromHtml($legacyHtml);
            }
        }
        if (!$normalized['runs']) $normalized['runs'] = [['text' => '']];

        return $normalized;
    }

    private function sanitizeRuns(array $runs): array
    {
        $out = [];
        foreach ($runs as $run) {
            if (!is_array($run)) continue;
            $text = $this->normalizePersian((string) ($run['text'] ?? ''));
            if ($text === '' && count($runs) > 1) continue;
            $item = ['id' => is_string($run['id'] ?? null) && $run['id'] !== '' ? $run['id'] : (string) Str::uuid(), 'text' => $text];
            foreach (['bold','italic','underline','strike'] as $flag) {
                if (array_key_exists($flag, $run)) $item[$flag] = (bool) $run[$flag];
            }
            foreach (['fontFamily','fontSize','color','highlight','direction','language','href'] as $key) {
                if (isset($run[$key]) && is_scalar($run[$key])) {
                    $item[$key] = mb_substr((string) $run[$key], 0, 160);
                }
            }
            $out[] = $item;
        }

        $merged = [];
        foreach ($out as $run) {
            $last = $merged[count($merged) - 1] ?? null;
            if ($last && $this->runStylesEqual($run, $last)) {
                $merged[count($merged) - 1]['text'] .= $run['text'];
            } else {
                $merged[] = $run;
            }
        }
        return $merged;
    }

    private function runStylesEqual(array $a, array $b): bool
    {
        unset($a['id'], $b['id'], $a['text'], $b['text']);
        return $a === $b;
    }

    private function sanitizeResources(mixed $resources): array
    {
        if (!is_array($resources)) return [];
        $out = [];
        foreach ($resources as $resource) {
            if (!is_array($resource)) continue;
            $type = (string) ($resource['type'] ?? '');
            if (!in_array($type, ['image','file'], true)) continue;
            $id = (string) ($resource['id'] ?? Str::uuid());
            $item = [
                'id' => mb_substr($id, 0, 160),
                'type' => $type,
                'mime' => mb_substr((string) ($resource['mime'] ?? ''), 0, 120),
                'name' => mb_substr((string) ($resource['name'] ?? ''), 0, 255),
                'width' => max(0, (int) ($resource['width'] ?? 0)),
                'height' => max(0, (int) ($resource['height'] ?? 0)),
            ];
            if (isset($resource['storage_path']) && is_string($resource['storage_path'])) {
                $item['storage_path'] = mb_substr($resource['storage_path'], 0, 500);
            }
            if (isset($resource['url']) && is_string($resource['url']) && str_starts_with($resource['url'], '/editor/')) {
                $item['url'] = mb_substr($resource['url'], 0, 1000);
            }
            if ($type === 'image' && isset($resource['source']) && is_string($resource['source'])) {
                // Resource identity is the stable id; source is sanitized payload, not the identity.
                if (strlen($resource['source']) <= 8_000_000 && preg_match('/^data:image\\/(?:png|jpeg|gif|webp);base64,/i', $resource['source'])) {
                    $item['source'] = $resource['source'];
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    private function sanitizeComments(mixed $comments): array
    {
        if (!is_array($comments)) return [];
        return array_values(array_filter(array_map(function ($comment) {
            if (!is_array($comment)) return null;
            return [
                'id' => (string) ($comment['id'] ?? Str::uuid()),
                'authorId' => $comment['authorId'] ?? $comment['author_id'] ?? null,
                'author' => mb_substr((string) ($comment['author'] ?? ''), 0, 160),
                'timestamp' => (string) ($comment['timestamp'] ?? $comment['created_at'] ?? now()->toIso8601String()),
                'text' => mb_substr((string) ($comment['text'] ?? ''), 0, 5000),
                'anchor' => is_array($comment['anchor'] ?? null) ? $comment['anchor'] : [],
                'resolved' => (bool) ($comment['resolved'] ?? false),
            ];
        }, $comments), fn ($v) => $v !== null));
    }

    private function sanitizeReviewChanges(mixed $changes): array
    {
        if (!is_array($changes)) return [];
        return array_values(array_filter(array_map(function ($change) {
            if (!is_array($change)) return null;
            $type = (string) ($change['type'] ?? 'formatting');
            if (!in_array($type, ['insertion','deletion','formatting'], true)) return null;
            $status = (string) ($change['status'] ?? 'pending');
            if (!in_array($status, ['pending','accepted','rejected'], true)) $status = 'pending';
            return [
                'id' => (string) ($change['id'] ?? Str::uuid()),
                'authorId' => $change['authorId'] ?? $change['author_id'] ?? null,
                'timestamp' => (string) ($change['timestamp'] ?? $change['created_at'] ?? now()->toIso8601String()),
                'type' => $type,
                'blockId' => (string) ($change['blockId'] ?? $change['block_id'] ?? ''),
                'start' => max(0, (int) ($change['start'] ?? 0)),
                'end' => max(0, (int) ($change['end'] ?? 0)),
                'before' => is_array($change['before'] ?? null) ? $change['before'] : [],
                'after' => is_array($change['after'] ?? null) ? $change['after'] : [],
                'status' => $status,
            ];
        }, $changes), fn ($v) => $v !== null));
    }

    private function sanitizeBookmarks(mixed $bookmarks): array
    {
        if (!is_array($bookmarks)) return [];
        return array_values(array_filter(array_map(function ($bookmark) {
            if (!is_array($bookmark)) return null;
            return [
                'id' => (string) ($bookmark['id'] ?? Str::uuid()),
                'name' => mb_substr((string) ($bookmark['name'] ?? 'نشانک'), 0, 160),
                'blockId' => (string) ($bookmark['blockId'] ?? $bookmark['block_id'] ?? ''),
                'offset' => max(0, (int) ($bookmark['offset'] ?? 0)),
            ];
        }, $bookmarks), fn ($v) => $v !== null));
    }

    private function sanitizeFields(mixed $fields): array
    {
        if (!is_array($fields)) return [];
        $allowed = ['pageNumber','pageCount','date','documentTitle'];
        $out = [];
        foreach ($fields as $field) {
            if (!is_array($field)) continue;
            $type = (string) ($field['type'] ?? $field['fieldType'] ?? '');
            if (!in_array($type, $allowed, true)) continue;
            $out[] = [
                'id' => (string) ($field['id'] ?? Str::uuid()),
                'type' => $type,
                'format' => mb_substr((string) ($field['format'] ?? 'default'), 0, 40),
            ];
        }
        return $out;
    }

    private function migrateDocumentModel(array $model, int $schema): array
    {
        $legacyBlocks = [];
        if (!empty($model['sections']) && is_array($model['sections'])) {
            foreach ($model['sections'] as $section) {
                foreach (($section['blocks'] ?? []) as $block) $legacyBlocks[] = $block;
            }
        } elseif (!empty($model['blocks']) && is_array($model['blocks'])) {
            $legacyBlocks = $model['blocks'];
        }

        $blocks = [];
        foreach ($legacyBlocks as $block) {
            if (!is_array($block)) continue;
            $html = (string) ($block['html'] ?? '');
            $runs = is_array($block['runs'] ?? null) ? $block['runs'] : $this->runsFromHtml($html ?: '<p>'.e((string) ($block['text'] ?? '')).'</p>');
            $new = [
                'id' => (string) ($block['id'] ?? Str::uuid()),
                'type' => in_array(($block['type'] ?? 'paragraph'), ['heading','quote','list','list_item','table','image','page_break','divider'], true) ? $block['type'] : 'paragraph',
            ];
            if ($new['type'] === 'heading') $new['level'] = max(1, min(6, (int) ($block['level'] ?? 2)));
            if (!in_array($new['type'], ['page_break','divider','image','table'], true)) $new['runs'] = $runs;
            elseif ($new['type'] === 'table' && !empty($block['rows'])) $new['rows'] = $block['rows'];
            elseif ($new['type'] === 'image') $new += Arr::only($block, ['resourceId','width','height','alt','alignment','wrapping','metadata']);
            $blocks[] = $new;
        }

        $model['sections'] = [[
            'id' => 'section-1',
            'settings' => [],
            'header' => ['blocks' => []],
            'footer' => ['blocks' => []],
            'blocks' => $blocks,
            'footnotes' => [],
        ]];
        $model['schema'] = self::CURRENT_SCHEMA;
        return $model;
    }

    private function runsFromHtml(string $html): array
    {
        $html = $this->sanitizeHtml($html);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        @$dom->loadHTML('<?xml encoding="UTF-8"><div id="farast-run-root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        $root = $dom->getElementById('farast-run-root');
        if (!$root) return [['text' => '']];

        $walk = function (\DOMNode $node, array $style = []) use (&$walk): array {
            $runs = [];
            foreach ($node->childNodes as $child) {
                $next = $style;
                if ($child instanceof \DOMElement) {
                    $tag = strtolower($child->tagName);
                    if (in_array($tag, ['strong','b'], true)) $next['bold'] = true;
                    if (in_array($tag, ['em','i'], true)) $next['italic'] = true;
                    if ($tag === 'u') $next['underline'] = true;
                    if (in_array($tag, ['s','strike'], true)) $next['strike'] = true;
                    if ($tag === 'a' && $child->hasAttribute('href')) $next['href'] = mb_substr($child->getAttribute('href'), 0, 160);
                    if ($child->hasAttribute('dir')) $next['direction'] = $child->getAttribute('dir') === 'ltr' ? 'ltr' : 'rtl';
                    if ($child->hasAttribute('lang')) $next['language'] = mb_substr($child->getAttribute('lang'), 0, 32);
                    if ($child->hasAttribute('style')) {
                        foreach (explode(';', $child->getAttribute('style')) as $declaration) {
                            [$k,$v] = array_pad(explode(':', $declaration, 2), 2, '');
                            $k = trim($k); $v = trim($v);
                            if ($k === 'font-family') $next['fontFamily'] = mb_substr($v, 0, 120);
                            if ($k === 'font-size') $next['fontSize'] = mb_substr($v, 0, 40);
                            if ($k === 'color') $next['color'] = mb_substr($v, 0, 40);
                            if ($k === 'background-color') $next['highlight'] = mb_substr($v, 0, 40);
                        }
                    }
                }
                if ($child instanceof \DOMText) {
                    $text = $this->normalizePersian($child->wholeText);
                    if ($text !== '') $runs[] = ['text' => $text] + $next;
                } else {
                    $runs = array_merge($runs, $walk($child, $next));
                }
            }
            return $runs;
        };

        return $this->sanitizeRuns($walk($root));
    }

    private function documentModelToHtml(array $model): string
    {
        $html = '';
        foreach (($model['sections'][0]['blocks'] ?? []) as $block) {
            $type = $block['type'] ?? 'paragraph';
            if ($type === 'page_break') {
                $html .= '<div class="farast-page-break" data-page-break="true"></div>';
                continue;
            }
            if ($type === 'divider') { $html .= '<hr>'; continue; }
            if ($type === 'image') {
                $resourceId = (string) ($block['resourceId'] ?? '');
                $resource = collect($model['resources'] ?? [])->first(fn ($item) => is_array($item) && (string) ($item['id'] ?? '') === $resourceId);
                $src = is_array($resource) ? (string) ($resource['url'] ?? $resource['source'] ?? '') : $resourceId;
                $alt = htmlspecialchars((string) ($block['alt'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $html .= '<p><img src="'.htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" alt="'.$alt.'"></p>';
                continue;
            }
            if ($type === 'table') {
                $html .= '<table><tbody>';
                foreach (($block['rows'] ?? []) as $row) {
                    $html .= '<tr>';
                    foreach (($row['cells'] ?? []) as $cell) {
                        $attrs = '';
                        if (($cell['rowSpan'] ?? 1) > 1) $attrs .= ' rowspan="'.(int) $cell['rowSpan'].'"';
                        if (($cell['colSpan'] ?? 1) > 1) $attrs .= ' colspan="'.(int) $cell['colSpan'].'"';
                        $html .= '<td'.$attrs.'>'.$this->runsToHtml($cell['runs'] ?? []).'</td>';
                    }
                    $html .= '</tr>';
                }
                $html .= '</tbody></table>';
                continue;
            }
            if ($type === 'list') {
                $tag = !empty($block['ordered']) ? 'ol' : 'ul';
                $html .= '<'.$tag.'>';
                foreach (($block['items'] ?? []) as $item) {
                    $html .= '<li>'.$this->runsToHtml($item['runs'] ?? []).'</li>';
                }
                $html .= '</'.$tag.'>';
                continue;
            }
            $tag = $type === 'heading' ? 'h'.max(1, min(6, (int) ($block['level'] ?? 2))) : ($type === 'quote' ? 'blockquote' : ($type === 'list_item' ? 'li' : 'p'));
            $attrs = '';
            $styles = [];
            if (!empty($block['alignment'])) $styles[] = 'text-align:'.$block['alignment'];
            if (!empty($block['lineHeight'])) $styles[] = 'line-height:'.htmlspecialchars((string) $block['lineHeight'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (isset($block['paragraphSpacing'])) $styles[] = 'margin-bottom:'.(int) $block['paragraphSpacing'].'px';
            if (!empty($block['indent'])) $styles[] = 'margin-inline-start:'.((int) $block['indent'] * 32).'px';
            if (!empty($block['direction'])) $attrs .= ' dir="'.$block['direction'].'"';
            if ($styles) $attrs .= ' style="'.implode(';', $styles).'"';
            $html .= '<'.$tag.$attrs.'>'.$this->runsToHtml($block['runs'] ?? []).'</'.$tag.'>';
        }
        foreach (($model['resources'] ?? []) as $resource) {
            if (!is_array($resource) || ($resource['type'] ?? '') !== 'image') continue;
            $src = (string) ($resource['source'] ?? '');
            if ($src !== '' && !str_contains($html, $src)) {
                // Keep unplaced resources recoverable in the compatibility HTML without rendering them.
                $html .= '<!-- farast-resource:'.str_replace('-->', '', $src).' -->';
            }
        }
        return $html ?: '<p><br></p>';
    }

    private function runsToHtml(array $runs): string
    {
        $html = '';
        foreach ($this->sanitizeRuns($runs) as $run) {
            $text = htmlspecialchars((string) $run['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $attrs = '';
            if (!empty($run['direction'])) $attrs .= ' dir="'.htmlspecialchars($run['direction'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
            if (!empty($run['language'])) $attrs .= ' lang="'.htmlspecialchars($run['language'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
            if (!empty($run['href'])) $attrs .= ' href="'.htmlspecialchars($run['href'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
            $styles = [];
            foreach (['fontFamily'=>'font-family','fontSize'=>'font-size','color'=>'color','highlight'=>'background-color'] as $key => $css) {
                if (!empty($run[$key])) $styles[] = $css.':'.htmlspecialchars($run[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            if ($styles) $attrs .= ' style="'.implode(';', $styles).'"';
            if (!empty($run['href'])) $text = '<a'.$attrs.'>'.$text.'</a>';
            else {
                $text = $attrs ? '<span'.$attrs.'>'.$text.'</span>' : $text;
            }
            if (!empty($run['strike'])) $text = '<s>'.$text.'</s>';
            if (!empty($run['underline'])) $text = '<u>'.$text.'</u>';
            if (!empty($run['italic'])) $text = '<em>'.$text.'</em>';
            if (!empty($run['bold'])) $text = '<strong>'.$text.'</strong>';
            $html .= $text;
        }
        return $html ?: '<br>';
    }

    private function plainTextFromModel(array $model): string
    {
        $text = '';
        foreach (($model['sections'] ?? []) as $section) {
            foreach (($section['blocks'] ?? []) as $block) {
                if (($block['type'] ?? '') === 'table') {
                    foreach (($block['rows'] ?? []) as $row) foreach (($row['cells'] ?? []) as $cell) {
                        $text .= implode('', array_map(fn ($r) => $r['text'] ?? '', $cell['runs'] ?? [])) . "\n";
                    }
                } else {
                    $text .= implode('', array_map(fn ($r) => $r['text'] ?? '', $block['runs'] ?? [])) . "\n";
                }
            }
        }
        return $this->normalizePersian(trim($text));
    }

    private function normalizePersian(string $text): string
    {
        return preg_replace(['/[يى]/u','/ك/u','/ۀ/u','/ـ/u','/\x{200C}{2,}/u'], ['ی','ک','هٔ','',"\u{200C}"], $text) ?? $text;
    }

    private function wordCount(string $text): int
    {
        if ($text === '') return 0;
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY));
    }
}
