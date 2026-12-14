<?php

namespace Tests\Feature;

use Tests\TestCase;

class ReaderToolbarIconographyTest extends TestCase
{
    public function test_reader_uses_local_icons_visible_labels_and_uncropped_page_thumbnails(): void
    {
        $readerStylesheet = public_path('css/farast-reader.css');
        $fontAwesomeStylesheet = public_path('css/fontawesome.css');
        $vazirmatnStylesheet = public_path('css/vazirmatn.css');
        $readerView = resource_path('views/store/reader.blade.php');
        $readerJavaScriptPath = public_path('js/farast-reader.js');

        $this->assertFileExists($readerStylesheet);
        $this->assertFileExists($fontAwesomeStylesheet);
        $this->assertFileExists($vazirmatnStylesheet);
        $this->assertFileExists(public_path('fonts/vazirmatn-variable.woff2'));
        $this->assertFileExists(public_path('fonts/fontawesome/fa-solid-900.woff2'));
        $this->assertFileExists(public_path('fonts/fontawesome/fa-regular-400.woff2'));

        $readerCss = file_get_contents($readerStylesheet);
        $fontAwesomeCss = file_get_contents($fontAwesomeStylesheet);
        $vazirmatnCss = file_get_contents($vazirmatnStylesheet);
        $readerBlade = file_get_contents($readerView);
        $readerJavaScript = file_get_contents($readerJavaScriptPath);

        $this->assertIsString($readerCss);
        $this->assertIsString($fontAwesomeCss);
        $this->assertIsString($vazirmatnCss);
        $this->assertIsString($readerBlade);
        $this->assertIsString($readerJavaScript);

        $localImport = "@import url('/css/fontawesome.css?v=20261214readericons1');";
        $this->assertStringContainsString($localImport, $readerCss);
        $this->assertLessThan(
            strpos($readerCss, 'html,body'),
            strpos($readerCss, $localImport),
            'The local icon stylesheet must load before Reader rules.'
        );

        $this->assertStringContainsString('fa-solid-900.woff2', $fontAwesomeCss);
        $this->assertStringContainsString('fa-regular-400.woff2', $fontAwesomeCss);
        $this->assertStringContainsString('farast-reader.css?v=20261214readerzoomaccess1', $readerBlade);
        $this->assertStringContainsString('@import url(\'/css/vazirmatn.css?v=20261214readerfont1\');', $readerCss);
        $this->assertStringContainsString('font-family:"Vazirmatn"', $vazirmatnCss);
        $this->assertStringContainsString('vazirmatn-variable.woff2', $vazirmatnCss);
        $this->assertStringContainsString('font-family:Vazirmatn,Tahoma,Arial,sans-serif', $readerCss);
        $this->assertStringContainsString('.farast-reader .farast-reader-heading span{font-family:inherit}', $readerCss);
        $this->assertStringContainsString('@media(max-width:920px)', $readerCss);
        $this->assertStringContainsString('overflow-x:auto', $readerCss);
        $this->assertStringContainsString('overscroll-behavior-inline:contain', $readerCss);
        $this->assertStringContainsString('farast-reader.js?v=20261214readerzoomaccess1', $readerBlade);
        $this->assertStringContainsString('role="tablist"', $readerBlade);
        $this->assertStringContainsString('data-reader-sidebar-tab="pages"', $readerBlade);
        $this->assertStringContainsString('data-reader-sidebar-tab="outline"', $readerBlade);
        $this->assertStringContainsString('data-reader-sidebar-tab="layers"', $readerBlade);
        $this->assertStringContainsString('id="reader-thumbs-panel"', $readerBlade);
        $this->assertStringContainsString('aria-controls="reader-outline"', $readerBlade);
        $this->assertStringContainsString('aria-controls="reader-layers"', $readerBlade);
        $this->assertStringContainsString('.farast-reader-sidebar-tab[aria-selected="true"]', $readerCss);
        $this->assertStringContainsString('const syncSidebarTabs=', $readerJavaScript);
        $this->assertStringContainsString('setSidebarTabAvailability(\'outline\',false)', $readerJavaScript);
        $this->assertStringContainsString('setSidebarTabAvailability(\'layers\',false)', $readerJavaScript);
        $this->assertStringContainsString('id="reader-zoom-presets"', $readerBlade);
        $this->assertStringContainsString('class="reader-zoom-label sr-only" aria-live="polite"', $readerBlade);
        $this->assertStringContainsString('value="125">۱۲۵٪', $readerBlade);
        $this->assertStringContainsString('id="reader-zoom-presets"', $readerJavaScript);
        $this->assertStringContainsString('zoomPresetSelect?.addEventListener(\'change\'', $readerJavaScript);
        $this->assertStringContainsString('role="group" aria-label="پیمایش صفحات"', $readerBlade);
        $this->assertStringContainsString('role="group" aria-label="اندازه و نمایش صفحه"', $readerBlade);
        $this->assertStringContainsString('role="group" aria-label="جست‌وجو در سند"', $readerBlade);
        $this->assertStringContainsString('role="group" aria-label="پنل‌ها و نمایشگر"', $readerBlade);
        $this->assertStringContainsString('.reader-zoom-presets:focus-visible', $readerCss);

        $this->assertStringNotContainsString(
            '.farast-reader i.fa-solid,.farast-reader i.fa-regular{display:none!important}',
            $readerCss
        );
        $this->assertStringNotContainsString(
            '.farast-reader .reader-tool[aria-label]:not(.reader-tool-wide)::after',
            $readerCss
        );
        $this->assertStringContainsString('display:inline!important', $readerCss);
        $this->assertStringContainsString('content:none', $readerCss);

        $this->assertStringContainsString('aspect-ratio:3/4', $readerCss);
        $this->assertStringContainsString('object-fit:contain', $readerCss);
        $this->assertStringContainsString('.farast-reader-thumb-preview canvas', $readerCss);
        $this->assertStringContainsString('.reader-tool:hover,.reader-tool:focus-visible', $readerCss);
        $this->assertStringContainsString('outline:2px solid #568cf0', $readerCss);
        $this->assertStringContainsString('width:min(100%,64px)', $readerCss);
        $this->assertStringContainsString('const THUMBNAIL_MAX_WIDTH=64,THUMBNAIL_MAX_HEIGHT=86;', $readerJavaScript);
        $this->assertStringContainsString('Math.min(THUMBNAIL_MAX_WIDTH/base.width,THUMBNAIL_MAX_HEIGHT/base.height)', $readerJavaScript);
    }
}
