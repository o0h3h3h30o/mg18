<?php

namespace App\Controllers;

use voku\helper\HtmlDomParser;
use App\Traits\BannerMerger;

/**
 * Crawl Controller - Refactored
 * Requires: composer require voku/simple_html_dom
 *
 * is_crawling: 0 = Done, 1 = Crawling, 2 = Need crawl
 */
class Crawl extends \CodeIgniter\Controller
{
    use BannerMerger;

    protected $db;
    protected string $savePath;

    public function initController(
        \CodeIgniter\HTTP\RequestInterface $request,
        \CodeIgniter\HTTP\ResponseInterface $response,
        \Psr\Log\LoggerInterface $logger
    ) {
        parent::initController($request, $response, $logger);

        // Progress output echoes crawled titles and URLs verbatim; serving it as
        // plain text keeps any markup in them from running in the browser.
        $response->setContentType('text/plain', 'UTF-8');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
    }

    public function __construct()
    {
        $this->db = \Config\Database::connect();
        $this->savePath = config('Manga')->savePath;
        helper('basic');
    }

    // =========================================================================
    // PUBLIC ENDPOINTS
    // =========================================================================

    /**
     * Crawl latest manga from manga18fx (pages 1-2)
     * Creates new manga + inserts chapters with source_url
     */
    public function index()
    {
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');

        for ($paged = 1; $paged <= 2; $paged++) {
            echo "-------- TRANG {$paged} --------\n";

            $mangaList = $this->getLatestManga("https://manga18fx.com/page/{$paged}");
            echo "Found " . count($mangaList) . " manga\n";

            foreach ($mangaList as $idx => $item) {
                $num = $idx + 1;

                // Chỉ xử lý manga có adult-badges (18+)
                if (!($item['is_18'] ?? 0)) {
                    echo "[{$num}] SKIP (not 18+): {$item['title']}\n";
                    continue;
                }

                $sourceUrl = 'https://manga18fx.com' . $item['source'];
                $existingManga = $this->findMangaByLink($sourceUrl);

                echo "\n[{$num}] {$item['title']} [18+] | Last: {$item['last_chapter']}\n";

                if (!$existingManga) {
                    echo "  => NEW manga\n";
                    $this->crawlNewManga($item, $sourceUrl, $paged);
                } else {
                    echo "  => EXISTS: #{$existingManga->id} {$existingManga->name} (ch1={$existingManga->chapter_1})\n";
                    $this->crawlNewChaptersForManga($existingManga, $item, $paged);
                }
            }
        }
        echo "\nDone.\n";
    }

    /**
     * Crawl chapters that need crawling (is_crawling = 2)
     * Downloads images from source_url and saves to local storage
     */
    public function crawlChapter()
    {
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');

        $items = $this->db->query(
            "SELECT * FROM chapter WHERE source_url != '' AND source_url IS NOT NULL AND is_show = 0 AND is_crawling = 0 ORDER BY id DESC LIMIT 20"
        )->getResult();

        if (empty($items)) {
            echo "No chapters to crawl.\n";
            return;
        }

        foreach ($items as $item) {
            $manga = $this->db->table('manga')->where('id', $item->manga_id)->get()->getRow();
            if (!$manga) {
                echo "Manga not found for chapter {$item->id}\n";
                continue;
            }

            // Double-check still needs crawl
            $check = $this->db->table('chapter')
                ->where('id', $item->id)
                ->where('is_crawling', 0)
                ->where('is_show', 0)
                ->countAllResults();
            if ($check < 1) {
                echo "Chapter {$item->id} already being crawled, skip.\n";
                continue;
            }

            echo "Crawling: {$manga->name} - {$item->name} ({$item->source_url})\n";

            if (str_contains($item->source_url, 'manga18')) {
                $this->crawlChapterFromManga18fx($item, $manga);
            } elseif (str_contains($item->source_url, 'mangadistrict')) {
                $this->crawlChapterFromMangaDistrict($item, $manga);
            } elseif (str_contains($item->source_url, 'manhwaread')) {
                $this->crawlChapterFromManhwaRead($item, $manga);
            } elseif (str_contains($item->source_url, 'submanhwa')) {
                $this->crawlChapterFromSubManhwa($item, $manga);
            } else {
                echo "Unknown source: {$item->source_url}\n";
            }

            sleep(5); // Rate limit between chapters
        }
        echo "\nDone.\n";
    }

    /**
     * Crawl chapters that have external pages (is_crawling = 2)
     * Downloads external images to local storage
     */
    public function crawlChapter2()
    {
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');

        $items = $this->db->table('chapter')
            ->where('is_show', 0)
            ->where('is_crawling', 2)
            ->orderBy('id', 'DESC')
            ->limit(20)
            ->get()->getResult();

        if (empty($items)) {
            echo "No chapters to crawl.\n";
            return;
        }

        foreach ($items as $item) {
            $manga = $this->db->table('manga')->where('id', $item->manga_id)->get()->getRow();
            if (!$manga) continue;

            // Double-check
            $check = $this->db->table('chapter')
                ->where('id', $item->id)
                ->where('is_crawling', 2)
                ->where('is_show', 0)
                ->countAllResults();
            if ($check < 1) {
                echo "Chapter {$item->id} already being crawled.\n";
                continue;
            }

            $pages = $this->db->table('page')
                ->where('chapter_id', $item->id)
                ->where('external', 1)
                ->get()->getResult();

            // No external pages in DB yet — parse source_url to create them
            if (empty($pages) && !empty($item->source_url)) {
                echo "  No pages in DB, parsing source_url: {$item->source_url}\n";
                $pages = $this->parseAndInsertExternalPages($item);
            }

            if (empty($pages)) {
                echo "Chapter {$item->id} has no external pages.\n";
                // Mark done so it doesn't keep retrying
                $this->db->table('chapter')->where('id', $item->id)->update(['is_crawling' => 0]);
                continue;
            }

            echo "Crawling external pages: {$manga->name} - {$item->name} ({$item->id})\n";

            // Set crawling
            $this->db->table('chapter')->where('id', $item->id)->update(['is_crawling' => 1]);

            // Prepare directory
            $chapterDir = $this->savePath . $manga->slug . '/chapters/' . $item->slug . '/';
            @mkdir($chapterDir, 0755, true);
            if (function_exists('chown') && function_exists('chgrp')) { @chown($chapterDir, 'www'); @chgrp($chapterDir, 'www'); }

            $savedPaths = [];
            foreach ($pages as $page) {
                $imageUrl = $page->image;
                $ext = $this->getImageExtension($imageUrl);
                $pageName = str_pad(basename((string) $page->slug), 3, '0', STR_PAD_LEFT) . '.' . $ext;

                $referer = $this->resolveImageReferer($imageUrl, $item->source_url ?? '');

                $rawdata = $this->fetchImageData($imageUrl, $referer);
                if ($rawdata) {
                    $finalName = $this->saveAndOptimizeImage($rawdata, $chapterDir, $pageName);
                    $this->db->table('page')->where('id', $page->id)->update([
                        'image'    => $finalName,
                        'external' => 0,
                    ]);
                    $savedPaths[] = $chapterDir . $finalName;
                    echo "  OK: Page {$finalName}\n";
                } else {
                    echo "  FAIL: Page {$pageName} ({$imageUrl})\n";
                }
            }

            // Apply banner to first/last actual saved page (preserves crawl order)
            $this->applyBannerToFiles($savedPaths);

            // Done
            $this->db->table('chapter')->where('id', $item->id)->update([
                'is_crawling' => 0,
                'is_show'     => 1,
            ]);
            $this->updateMangaLatestChapters($item->manga_id);

            echo "  Completed chapter {$item->id}\n";
        }
        echo "\nDone.\n";
    }

    /**
     * Scan the 50 most recent chapters and re-download any pages still
     * marked external=1 (the original download likely failed earlier).
     *
     * Unlike crawlChapter2 this doesn't touch is_show / is_crawling state
     * and skips the banner step (it was applied on the initial crawl).
     */
    public function recheckExternalPages()
    {
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');

        $chapters = $this->db->table('chapter')
            ->orderBy('id', 'DESC')
            ->limit(50)
            ->get()->getResult();

        $totalFixed = 0;
        $totalFailed = 0;

        foreach ($chapters as $item) {
            $pages = $this->db->table('page')
                ->where('chapter_id', $item->id)
                ->where('external', 1)
                ->get()->getResult();
            if (empty($pages)) continue;

            $manga = $this->db->table('manga')->where('id', $item->manga_id)->get()->getRow();
            if (!$manga) continue;

            $chapterDir = $this->savePath . $manga->slug . '/chapters/' . $item->slug . '/';
            @mkdir($chapterDir, 0755, true);
            if (function_exists('chown') && function_exists('chgrp')) { @chown($chapterDir, 'www'); @chgrp($chapterDir, 'www'); }

            echo "Chapter {$item->id} ({$manga->name} - {$item->name}): " . count($pages) . " external page(s)\n";

            foreach ($pages as $page) {
                $imageUrl = $page->image;
                $ext = $this->getImageExtension($imageUrl);
                $pageName = str_pad(basename((string) $page->slug), 3, '0', STR_PAD_LEFT) . '.' . $ext;

                $referer = $this->resolveImageReferer($imageUrl, $item->source_url ?? '');
                $rawdata = $this->fetchImageData($imageUrl, $referer);

                if ($rawdata) {
                    $finalName = $this->saveAndOptimizeImage($rawdata, $chapterDir, $pageName);
                    $this->db->table('page')->where('id', $page->id)->update([
                        'image'    => $finalName,
                        'external' => 0,
                    ]);
                    $totalFixed++;
                    echo "  OK: page {$page->slug} -> {$finalName}\n";
                } else {
                    $totalFailed++;
                    echo "  FAIL: page {$page->slug} ({$imageUrl})\n";
                }
            }
        }

        echo "\nDone. Fixed: {$totalFixed} | Failed: {$totalFailed}\n";
    }

    /**
     * Reset views: day (always) + month (if 1st of month)
     */
    public function resetView()
    {
        $this->db->query('UPDATE manga SET view_day = 0');
        echo "Reset view_day done.\n";

        if ((int)date('j') === 1) {
            $this->db->query('UPDATE manga SET view_month = 0');
            echo "Reset view_month done (1st of month).\n";
        }
    }

    /**
     * Crawl single manga from a supported source by URL.
     * Routes to the appropriate handler based on the URL host.
     *
     * Supported sources:
     *   - mangadistrict.com  -> mangadistrict flow (Madara theme)
     *   - manhwaread.com     -> manhwaread flow (custom theme)
     *
     * Usage:
     *   /crawl/mangadistrict?url=https://mangadistrict.com/series/cuck-thology/
     *   /crawl/mangadistrict?url=https://manhwaread.com/manhwa/landlord-sisters/
     */
    public function mangadistrict()
    {
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');

        $sourceUrl = trim($this->request->getGet('url') ?? '');

        // Auto-dispatch to manhwaread handler when URL belongs there
        if ($sourceUrl && $this->urlHostIs($sourceUrl, 'manhwaread.com')) {
            $this->manhwaread();
            return;
        }

        if (!$sourceUrl || !$this->urlHostIs($sourceUrl, 'mangadistrict.com')) {
            echo "Usage: /crawl/mangadistrict?url=<mangadistrict.com|manhwaread.com URL>\n";
            return;
        }

        echo "=== MangaDistrict Crawl ===\n";
        echo "URL: {$sourceUrl}\n\n";

        try {

        // Fetch page
        $html = $this->fetchUrl($sourceUrl, 'https://mangadistrict.com');
        if (!$html) {
            echo "FAILED: Could not fetch page.\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);
        $data = $this->parseMangaDistrictPage($dom);
        $chapters = $this->parseMangaDistrictChapters($dom, $sourceUrl);

        if (!$data['name']) {
            echo "FAILED: Could not parse manga name.\n";
            return;
        }

        echo "Title: {$data['name']}\n";
        echo "Alt: {$data['otherNames']}\n";
        echo "Author: {$data['author']} | Artist: {$data['artist']}\n";
        echo "Categories: " . implode(', ', $data['categories']) . "\n";
        echo "Chapters found: " . count($chapters) . "\n";
        echo "Cover: {$data['image']}\n\n";

        // Check if manga already exists — match only the last-segment slug of the URL
        // so different host prefixes or extra query params still resolve to the same manga.
        // e.g. https://mangadistrict.com/series/secret-class-uncensored-fan-edition/ -> "secret-class-uncensored-fan-edition"
        $urlSlug = basename(rtrim(parse_url($sourceUrl, PHP_URL_PATH) ?? '', '/'));
        $existingManga = $this->findMangaByUrlSlug($urlSlug);
        if (!$existingManga) {
            $existingManga = $this->findMangaByName($data['name']);
        }

        if ($existingManga) {
            $mangaId = $existingManga->id;
            $slug = $existingManga->slug;

            // Append source URL if not already there
            $links = $existingManga->from_manga18fx ?? '';
            if (!str_contains($links, $sourceUrl)) {
                $links = rtrim($links, ',') . ',' . $sourceUrl . ',';
            }

            $this->db->table('manga')->where('id', $mangaId)->update([
                'from_manga18fx' => $links,
                '_authors'       => $data['author'],
                '_artists'       => $data['artist'],
                'summary'        => $data['summary'],
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            echo "=> Updated existing manga #{$mangaId} - {$existingManga->name}\n\n";

            // DEBUG: force re-download cover with ?cover=1 to reproduce the bug
            if ($this->request->getGet('cover') && $data['image']) {
                echo "=> [DEBUG] Forcing cover re-download...\n";
                $this->downloadCoverFrom($slug, $data['image'], 'https://mangadistrict.com/', true);
            }
        } else {
            // Create new manga
            $slug = $this->slugify($data['name']);
            $existSlug = $this->db->table('manga')->where('slug', $slug)->countAllResults();
            if ($existSlug > 0) {
                $slug .= '-' . time();
            }

            $this->db->table('manga')->insert([
                'name'           => $data['name'],
                'otherNames'     => $data['otherNames'],
                'from_manga18fx' => $sourceUrl . ',',
                'is_public'      => 1,
                'cover'          => 1,
                'user_id'        => 1,
                'status_id'      => 1,
                'slug'           => $slug,
                '_authors'       => $data['author'],
                '_artists'       => $data['artist'],
                'summary'        => $data['summary'],
                'created_at'     => date('Y-m-d H:i:s'),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            $mangaId = $this->db->insertID();

            // Download cover with mangadistrict referer (debug mode ON)
            if ($data['image']) {
                $this->downloadCoverFrom($slug, $data['image'], 'https://mangadistrict.com/', true);
            }

            // Insert categories
            $this->insertCategories($mangaId, $data['categories']);

            // Insert authors & artists
            if ($data['author']) $this->insertAuthorsArtists($mangaId, $data['author'], 1);
            if ($data['artist']) $this->insertAuthorsArtists($mangaId, $data['artist'], 2);

            echo "=> Created manga #{$mangaId} - {$data['name']} (slug: {$slug})\n\n";
        }

        // Insert chapters (is_crawling=0, is_show=0 → sẽ được crawlChapter() xử lý)
        $inserted = 0;
        $skipped = 0;
        foreach ($chapters as $chUrl) {
            $number = $this->extractChapterNumberFromMangaDistrict($chUrl);
            if ($number <= 0) {
                echo "  ? Skip (no number): {$chUrl}\n";
                continue;
            }

            // Check duplicate by number
            $exists = $this->db->table('chapter')
                ->where('number', $number)
                ->where('manga_id', $mangaId)
                ->countAllResults();
            if ($exists > 0) {
                $skipped++;
                continue;
            }

            $chSlug = 'chapter-' . str_replace('.', '-', $number);

            $this->db->table('chapter')->insert([
                'slug'        => $chSlug,
                'name'        => 'Chapter ' . $number,
                'number'      => $number,
                'volume'      => 0,
                'manga_id'    => $mangaId,
                'user_id'     => 1,
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
                'view'        => 0,
                'is_show'     => 0,
                'is_crawling' => 0,
                'source_url'  => $chUrl,
            ]);
            echo "  + Chapter {$number} ({$chUrl})\n";
            $inserted++;
        }

        // Update manga latest chapter info
        if ($inserted > 0) {
            $this->updateMangaLatestChapters($mangaId);
        }

        echo "\n=== Done ===\n";
        echo "Inserted: {$inserted} | Skipped (exists): {$skipped}\n";
        echo "Next: Run /crawl/crawlChapter to download images.\n";

        } catch (\Throwable $e) {
            // Details go to the log, not the response: they expose server paths.
            log_message('error', 'mangadistrict crawl failed: {exception}', ['exception' => $e]);
            echo "\n=== FAILED: " . get_class($e) . " (details in the application log) ===\n";
        }
    }

    /**
     * First element matching $selector, or null when nothing matches.
     *
     * voku/simple-html-dom returns a SimpleHtmlDomBlank object - not null -
     * from find($selector, 0), so `if ($dom->find($sel, 0))` is always true and
     * a selector that has stopped matching degrades into a silent empty string
     * instead of a visible failure. The collection form does report an empty
     * match, but only through count(): empty() on it is false, it being an
     * object.
     */
    private function domFirst($dom, string $selector)
    {
        if (!$dom) return null;

        $found = $dom->find($selector);
        if (!is_countable($found) || count($found) === 0) return null;

        foreach ($found as $el) return $el;

        return null;
    }

    /**
     * All elements matching $selector, as a plain array (empty when no match).
     */
    private function domAll($dom, string $selector): array
    {
        if (!$dom) return [];

        $found = $dom->find($selector);
        if (!is_countable($found) || count($found) === 0) return [];

        $out = [];
        foreach ($found as $el) $out[] = $el;

        return $out;
    }
    /**
     * Parse mangadistrict manga detail page (by label, not index)
     */
    private function parseMangaDistrictPage($dom): array
    {
        $data = [
            'name' => '', 'otherNames' => '', 'author' => '',
            'artist' => '', 'summary' => '', 'image' => '', 'categories' => [],
        ];

        $clean = fn($s) => trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($s, ENT_QUOTES, 'UTF-8'))));

        // mangadistrict moved the series page onto a child theme (body.mtp-on)
        // and dropped every selector this relied on. They survive inside the
        // theme's CSS, so grepping the page still finds them - but they match
        // nothing in the markup. New selectors come first; the old ones stay as
        // a fallback for anything still served the previous layout. Chapter
        // reading pages were not touched, so crawlChapterFromMangaDistrict()
        // keeps working unchanged.
        $titleEl = $this->domFirst($dom, 'h1.mtp-title')
            ?? $this->domFirst($dom, '.post-title h1');
        if ($titleEl) $data['name'] = $clean($titleEl->innertext);

        // Alternative titles only ever existed in the old layout.
        foreach ($this->domAll($dom, '.post-content_item') as $item) {
            $heading = $this->domFirst($item, '.summary-heading h5');
            if (!$heading) continue;
            if (!str_contains(strtolower(trim($heading->text())), 'alternative')) continue;

            $content = $this->domFirst($item, '.summary-content');
            if ($content) $data['otherNames'] = $clean($content->innertext);
        }

        // Author and artist are old-layout only: the new series page does not
        // display them, so they stay empty for series crawled from it.
        $author = $this->domFirst($dom, '.author-content');
        if ($author) $data['author'] = $clean($author->innertext);

        $artist = $this->domFirst($dom, '.artist-content');
        if ($artist) $data['artist'] = $clean($artist->innertext);

        // Genres: a.mtp-chip / .genres-content a
        // Tags:   a.mtp-tag  / .tags-content a   (new layout prefixes them '#')
        $catEls = $this->domAll($dom, 'a.mtp-chip');
        if (!$catEls) $catEls = $this->domAll($dom, '.genres-content a');

        $tagEls = $this->domAll($dom, 'a.mtp-tag');
        if (!$tagEls) $tagEls = $this->domAll($dom, '.tags-content a');

        foreach (array_merge($catEls, $tagEls) as $a) {
            $name = trim(ltrim(trim($a->text()), '#'));
            if ($name !== '') $data['categories'][] = $name;
        }
        $data['categories'] = array_values(array_unique($data['categories']));

        $summary = $this->domFirst($dom, '#mtp-summary .mtp-clamp-body')
            ?? $this->domFirst($dom, '.mtp-summary .mtp-clamp-body')
            ?? $this->domFirst($dom, '.summary__content');
        if ($summary) $data['summary'] = $clean($summary->innertext);

        $img = $this->domFirst($dom, '.mtp-cover img')
            ?? $this->domFirst($dom, '.summary_image img');
        if ($img) {
            $data['image'] = trim($img->getAttribute('data-src') ?: $img->getAttribute('src') ?: '');
        }

        return $data;
    }

    /**
     * Parse chapter list from mangadistrict
     * First tries HTML dom, if empty fetches via AJAX (Madara theme loads chapters dynamically)
     */
    private function parseMangaDistrictChapters($dom, string $sourceUrl = ''): array
    {
        // Try direct HTML first
        $chapters = $this->extractChapterLinks($dom);

        // If no chapters found, try AJAX endpoint (Madara theme)
        if (empty($chapters) && $sourceUrl) {
            echo "No chapters in HTML, trying AJAX...\n";

            // Extract manga post ID from page
            $postId = '';
            // Try data-id on manga container
            $mangaEl = $this->domFirst($dom, '#manga-chapters-holder')
                ?? $this->domFirst($dom, '.manga-page');
            if ($mangaEl) {
                $postId = $mangaEl->getAttribute('data-id') ?: '';
            }
            // Try wp shortlink or input hidden
            if (!$postId) {
                $shortlink = $this->domFirst($dom, 'link[rel="shortlink"]');
                if ($shortlink) {
                    $href = $shortlink->getAttribute('href') ?: '';
                    if (preg_match('/\?p=(\d+)/', $href, $m)) {
                        $postId = $m[1];
                    }
                }
            }

            if ($postId) {
                $ajaxUrl = 'https://mangadistrict.com/wp-admin/admin-ajax.php';
                $ajaxHtml = $this->fetchPost($ajaxUrl, [
                    'action' => 'manga_get_chapters',
                    'manga'  => $postId,
                ], 'https://mangadistrict.com');

                if ($ajaxHtml) {
                    $ajaxDom = HtmlDomParser::str_get_html($ajaxHtml);
                    $chapters = $this->extractChapterLinks($ajaxDom);
                    echo "AJAX returned " . count($chapters) . " chapters.\n";
                }
            } else {
                echo "Could not find manga post ID for AJAX chapter fetch.\n";
            }
        }

        return $chapters;
    }

    /**
     * Extract chapter links from DOM (shared between HTML and AJAX response)
     * Deduplicates by chapter number — mangadistrict has multiple versions (v1, v2) per chapter
     * Only keeps the first URL encountered per chapter number
     */
    private function extractChapterLinks($dom): array
    {
        $chapters = [];

        // ol.mtp-ch-list is the child theme's list; li.wp-manga-chapter is the
        // old Madara layout, which is also what the AJAX endpoint returns.
        $links = $this->domAll($dom, 'ol.mtp-ch-list a.mtp-ch-a');
        if (!$links) $links = $this->domAll($dom, 'li.wp-manga-chapter a');

        $seenUrl = [];
        $seenNumber = [];
        foreach ($links as $a) {
            $href = trim($a->href ?? '');
            if (!$href || isset($seenUrl[$href])) continue;
            $text = trim($a->text());
            if (!$text) continue;
            $seenUrl[$href] = true;

            // Extract the real chapter number (ignore version suffix like _1)
            $number = $this->extractChapterNumberFromMangaDistrict($href);
            if ($number <= 0) continue;

            // Only keep first URL per chapter number
            $numKey = (string) $number;
            if (isset($seenNumber[$numKey])) continue;
            $seenNumber[$numKey] = true;

            $chapters[] = $href;
        }
        return $chapters;
    }

    /**
     * Extract real chapter number from mangadistrict URL
     * URL pattern: .../chapter-165_1/ (the _1 is version, not sub-chapter)
     * We extract just the number after "chapter-"
     */
    private function extractChapterNumberFromMangaDistrict(string $url): float
    {
        // Get last meaningful path segment containing "chapter"
        $parts = explode('/', trim($url, '/'));
        $chapterPart = '';
        foreach (array_reverse($parts) as $part) {
            if (str_contains($part, 'chapter')) {
                $chapterPart = $part;
                break;
            }
        }
        if (!$chapterPart) return 0;

        // chapter-165_1 → extract 165 (ignore _1 version suffix)
        // chapter-12-5  → extract 12.5 (real sub-chapter with hyphen)
        if (preg_match('/chapter[_-]?(\d+)(?:[_-](\d+))?/', $chapterPart, $m)) {
            // If the URL has version path like /v1-.../chapter-165_1/
            // the _1 is the version, real number is just 165
            $hasVersionPath = (bool) preg_match('/\/v\d+[_-]/', $url);

            if ($hasVersionPath && isset($m[2])) {
                // Version URL: _1 is version suffix, ignore it
                return (float) $m[1];
            } elseif (isset($m[2])) {
                // No version path: treat as sub-chapter (e.g., chapter-12-5 = 12.5)
                return (float) ($m[1] . '.' . $m[2]);
            }
            return (float) $m[1];
        }

        return 0;
    }

    // =========================================================================
    // MANHWAREAD SOURCE
    // =========================================================================

    /**
     * Crawl single manga from manhwaread by URL
     * Usage: /crawl/manhwaread?url=https://manhwaread.com/manhwa/landlord-sisters/
     */
    public function manhwaread()
    {
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');

        $sourceUrl = trim($this->request->getGet('url') ?? '');
        if (!$sourceUrl || !$this->urlHostIs($sourceUrl, 'manhwaread.com')) {
            echo "Usage: /crawl/manhwaread?url=https://manhwaread.com/manhwa/xxx/\n";
            return;
        }

        echo "=== ManhwaRead Crawl ===\n";
        echo "URL: {$sourceUrl}\n\n";

        $html = $this->fetchUrl($sourceUrl, 'https://manhwaread.com');
        if (!$html) {
            echo "FAILED: Could not fetch page.\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);
        $data = $this->parseManhwaReadPage($dom);
        $chapters = $this->parseManhwaReadChapters($dom, $sourceUrl);

        if (!$data['name']) {
            echo "FAILED: Could not parse manga name.\n";
            return;
        }

        echo "Title: {$data['name']}\n";
        echo "Alt: {$data['otherNames']}\n";
        echo "Author: {$data['author']} | Artist: {$data['artist']}\n";
        echo "Categories: " . implode(', ', $data['categories']) . "\n";
        echo "Chapters found: " . count($chapters) . "\n";
        echo "Cover: {$data['image']}\n\n";

        // Match existing manga by URL slug (last segment of path)
        // e.g. https://manhwaread.com/manhwa/landlord-sisters/ -> "landlord-sisters"
        $urlSlug = basename(rtrim(parse_url($sourceUrl, PHP_URL_PATH) ?? '', '/'));
        $existingManga = $this->findMangaByUrlSlug($urlSlug);
        if (!$existingManga) {
            $existingManga = $this->findMangaByName($data['name']);
        }

        if ($existingManga) {
            $mangaId = $existingManga->id;
            $slug = $existingManga->slug;

            $links = $existingManga->from_manga18fx ?? '';
            if (!str_contains($links, $sourceUrl)) {
                $links = rtrim($links, ',') . ',' . $sourceUrl . ',';
            }

            $this->db->table('manga')->where('id', $mangaId)->update([
                'from_manga18fx' => $links,
                '_authors'       => $data['author'],
                '_artists'       => $data['artist'],
                'summary'        => $data['summary'],
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            echo "=> Updated existing manga #{$mangaId} - {$existingManga->name}\n\n";
        } else {
            $slug = $this->slugify($data['name']);
            $existSlug = $this->db->table('manga')->where('slug', $slug)->countAllResults();
            if ($existSlug > 0) {
                $slug .= '-' . time();
            }

            $this->db->table('manga')->insert([
                'name'           => $data['name'],
                'otherNames'     => $data['otherNames'],
                'from_manga18fx' => $sourceUrl . ',',
                'is_public'      => 1,
                'cover'          => 1,
                'user_id'        => 1,
                'status_id'      => 1,
                'slug'           => $slug,
                '_authors'       => $data['author'],
                '_artists'       => $data['artist'],
                'summary'        => $data['summary'],
                'created_at'     => date('Y-m-d H:i:s'),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            $mangaId = $this->db->insertID();

            if ($data['image']) {
                $this->downloadCoverFrom($slug, $data['image'], 'https://manhwaread.com/');
            }

            $this->insertCategories($mangaId, $data['categories']);
            if ($data['author']) $this->insertAuthorsArtists($mangaId, $data['author'], 1);
            if ($data['artist']) $this->insertAuthorsArtists($mangaId, $data['artist'], 2);

            echo "=> Created manga #{$mangaId} - {$data['name']} (slug: {$slug})\n\n";
        }

        // Insert chapters
        $inserted = 0;
        $skipped = 0;
        foreach ($chapters as $chUrl) {
            $number = $this->extractChapterNumberFromManhwaRead($chUrl);
            if ($number <= 0) {
                echo "  ? Skip (no number): {$chUrl}\n";
                continue;
            }

            $exists = $this->db->table('chapter')
                ->where('number', $number)
                ->where('manga_id', $mangaId)
                ->countAllResults();
            if ($exists > 0) {
                $skipped++;
                continue;
            }

            $chSlug = 'chapter-' . str_replace('.', '-', (string) $number);

            $this->db->table('chapter')->insert([
                'slug'        => $chSlug,
                'name'        => 'Chapter ' . $number,
                'number'      => $number,
                'volume'      => 0,
                'manga_id'    => $mangaId,
                'user_id'     => 1,
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
                'view'        => 0,
                'is_show'     => 0,
                'is_crawling' => 0,
                'source_url'  => $chUrl,
            ]);
            echo "  + Chapter {$number} ({$chUrl})\n";
            $inserted++;
        }

        if ($inserted > 0) {
            $this->updateMangaLatestChapters($mangaId);
        }

        echo "\n=== Done === inserted: {$inserted}, skipped existing: {$skipped}\n";
    }

    /**
     * Parse manhwaread series detail page (custom theme — not Madara)
     * Structure:
     *   - Title:        h1 inside .manga-titles
     *   - Other names:  h2 inside .manga-titles
     *   - Cover:        first <img> in #mangaSummary  (also og:image meta)
     *   - Description:  #mangaDesc .manga-desc__content > p
     *   - Genres:       .manga-genres > a (text)
     *   - Author/Artist/Tags: <a href="/author/..."> or "/artist/..." > <span class="text-gray-100">Name</span>
     */
    private function parseManhwaReadPage($dom): array
    {
        $data = [
            'name' => '', 'otherNames' => '', 'author' => '',
            'artist' => '', 'summary' => '', 'image' => '', 'categories' => [],
        ];

        $clean = fn($s) => trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($s, ENT_QUOTES, 'UTF-8'))));

        // Title
        $titleEl = $dom->find('section#mangaSummary .manga-titles h1', 0);
        if (!$titleEl) $titleEl = $dom->find('h1.text-3xl', 0);
        if ($titleEl) $data['name'] = $clean($titleEl->innertext);

        // Other names
        $altEl = $dom->find('section#mangaSummary .manga-titles h2', 0);
        if ($altEl) $data['otherNames'] = $clean($altEl->innertext);

        // Cover image — prefer og:image (highest quality), fallback to first img in section
        $og = $dom->find('meta[property="og:image"]', 0);
        if ($og) $data['image'] = trim($og->getAttribute('content') ?? '');
        if (!$data['image']) {
            $coverEl = $dom->find('section#mangaSummary img', 0);
            if ($coverEl) {
                $data['image'] = trim($coverEl->getAttribute('data-src') ?: $coverEl->getAttribute('src') ?: '');
            }
        }

        // Description
        $descEl = $dom->find('#mangaDesc .manga-desc__content', 0);
        if ($descEl) $data['summary'] = $clean($descEl->innertext);

        // Genres
        $genres = [];
        foreach ($dom->find('.manga-genres a') as $a) {
            $name = $clean($a->innertext);
            if ($name) $genres[] = $name;
        }
        $data['categories'] = array_values(array_unique($genres));

        // Author / Artist — look for <a href="/author/..."> and <a href="/artist/...">
        $authors = [];
        $artists = [];
        foreach ($dom->find('a[rel="tag"]') as $a) {
            $href = $a->getAttribute('href') ?? '';
            $span = $a->find('span', 0);
            if (!$span) continue;
            $name = $clean($span->innertext);
            if (!$name) continue;
            if (str_contains($href, '/author/')) $authors[] = $name;
            elseif (str_contains($href, '/artist/')) $artists[] = $name;
        }
        $data['author'] = implode(', ', array_unique($authors));
        $data['artist'] = implode(', ', array_unique($artists));

        return $data;
    }

    /**
     * Parse chapter list from manhwaread for one series.
     *
     * The series page has TWO sets of `a.chapter-item`:
     *   1. The real chapter list inside #chaptersList
     *   2. "Related / recommended manga" cards at the bottom which each
     *      include 1-2 latest chapters of OTHER manga, also using the
     *      .chapter-item class.
     * To avoid mixing those in (and skipping legitimate chapters of our
     * series because their number happens to match), we scope the search
     * to #chaptersList AND only accept hrefs whose path starts with
     * /manhwa/<series-slug>/.
     */
    private function parseManhwaReadChapters($dom, string $sourceUrl): array
    {
        $seriesSlug = basename(rtrim(parse_url($sourceUrl, PHP_URL_PATH) ?? '', '/'));
        if ($seriesSlug === '') return [];
        $expectedPrefix = '/manhwa/' . $seriesSlug . '/';

        // Prefer the explicit chapter-list container; fall back to a
        // site-wide query filtered by URL prefix if the container ID isn't
        // there for some reason.
        $list = $dom->find('#chaptersList', 0);
        $links = $list ? $list->find('a.chapter-item') : $dom->find('a.chapter-item');

        $chapters = [];
        $seenUrl = [];
        $seenNumber = [];

        foreach ($links as $a) {
            $href = trim($a->href ?? '');
            if (!$href) continue;

            // Reject anything outside this series
            $path = parse_url($href, PHP_URL_PATH) ?? $href;
            if (!str_starts_with($path, $expectedPrefix)) continue;

            if (isset($seenUrl[$href])) continue;
            $seenUrl[$href] = true;

            $number = $this->extractChapterNumberFromManhwaRead($href);
            if ($number <= 0) continue;

            $numKey = (string) $number;
            if (isset($seenNumber[$numKey])) continue;
            $seenNumber[$numKey] = true;

            // Normalize to absolute URL
            if (str_starts_with($href, '/')) {
                $href = 'https://manhwaread.com' . $href;
            }
            $chapters[] = $href;
        }

        return $chapters;
    }

    /**
     * Extract chapter number from manhwaread URL.
     *   chapter-01                       → 1
     *   chapter-001                      → 1
     *   chapter-156x5-epilogue-the-end   → 156.5
     *   chapter-156-side-story-18        → 156
     */
    private function extractChapterNumberFromManhwaRead(string $url): float
    {
        $parts = explode('/', trim($url, '/'));
        $chapterPart = '';
        foreach (array_reverse($parts) as $part) {
            if (str_contains($part, 'chapter')) {
                $chapterPart = $part;
                break;
            }
        }
        if (!$chapterPart) return 0;

        // Match main number, optional 'xN' subchapter (e.g. 156x5)
        if (preg_match('/chapter-?(\d+)(?:x(\d+))?/i', $chapterPart, $m)) {
            if (!empty($m[2])) {
                return (float) ($m[1] . '.' . $m[2]);
            }
            return (float) $m[1];
        }
        return 0;
    }

    /**
     * Crawl one chapter from manhwaread.
     * Chapter reader page embeds image list inside:
     *   var chapterData = {"data":"<base64 JSON>","base":"https://manread.xyz/<mangaId>"};
     * The decoded data is an array of {"src":"<chapterId>/mr_001.jpg","w":...,"h":...}
     * Full image URL = base + "/" + src
     */
    private function crawlChapterFromManhwaRead(object $chapter, object $manga): void
    {
        $html = $this->fetchUrl($chapter->source_url, 'https://manhwaread.com');
        if (!$html) {
            echo "  Failed to fetch manhwaread chapter page.\n";
            return;
        }

        // Extract chapterData JS variable
        if (!preg_match('/var\s+chapterData\s*=\s*(\{[^;]+\})\s*;/', $html, $m)) {
            echo "  No chapterData found.\n";
            return;
        }

        $obj = json_decode($m[1], true);
        if (!is_array($obj) || empty($obj['data']) || empty($obj['base'])) {
            echo "  Invalid chapterData object.\n";
            return;
        }

        $decoded = base64_decode($obj['data'], true);
        if ($decoded === false) {
            echo "  Failed to base64-decode chapterData.\n";
            return;
        }
        $pages = json_decode($decoded, true);
        if (!is_array($pages) || empty($pages)) {
            echo "  No pages in decoded chapterData.\n";
            return;
        }

        $base = rtrim($obj['base'], '/');

        // Set crawling status
        $this->db->table('chapter')->where('id', $chapter->id)->update(['is_crawling' => 1]);

        // Prepare chapter directory
        $chapterDir = $this->savePath . $manga->slug . '/chapters/' . $chapter->slug . '/';
        @mkdir($chapterDir, 0755, true);

        $index = 1;
        $successCount = 0;
        $savedPaths = [];

        foreach ($pages as $p) {
            $src = $p['src'] ?? '';
            if (!$src) continue;

            $imgUrl = $base . '/' . ltrim($src, '/');
            $ext = $this->getImageExtension($imgUrl);
            $pageName = str_pad($index, 2, '0', STR_PAD_LEFT) . '.' . $ext;

            echo "  Downloading page {$index}: " . substr($imgUrl, 0, 80) . "...\n";

            $imageData = $this->fetchImageData($imgUrl, 'https://manhwaread.com/');
            if (!$imageData) {
                echo "  FAILED: page {$index}\n";
                $index++;
                continue;
            }

            $finalName = $this->saveAndOptimizeImage($imageData, $chapterDir, $pageName);

            $this->db->table('page')->insert([
                'slug'       => $index,
                'image'      => $finalName,
                'external'   => 0,
                'chapter_id' => $chapter->id,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $savedPaths[] = $chapterDir . $finalName;
            $successCount++;
            echo "  OK: {$manga->name} - Chapter {$chapter->number} - Page: {$finalName}\n";
            $index++;
        }

        // Apply banner to first/last actual saved page
        $this->applyBannerToFiles($savedPaths);

        $this->db->table('chapter')->where('id', $chapter->id)->update([
            'is_crawling' => 0,
            'is_show'     => 1,
        ]);
        $this->updateMangaLatestChapters($chapter->manga_id);

        echo "  Completed: {$successCount} pages downloaded.\n";
    }

    /**
     * Crawl a single chapter from submanhwa.com
     * Images live in `#all` and may use src or data-src (lazy-load).
     */
    private function crawlChapterFromSubManhwa(object $chapter, object $manga): void
    {
        $html = $this->fetchUrl($chapter->source_url, 'https://submanhwa.com');
        if (!$html) {
            echo "  Failed to fetch submanhwa page.\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);
        $container = $dom->find('#all', 0);
        if (!$container) {
            echo "  No #all container found.\n";
            return;
        }

        $imgDoms = $container->find('img');
        if (empty($imgDoms)) {
            echo "  No images found in #all.\n";
            return;
        }

        $this->db->table('chapter')->where('id', $chapter->id)->update(['is_crawling' => 1]);

        $chapterDir = $this->savePath . $manga->slug . '/chapters/' . $chapter->slug . '/';
        @mkdir($chapterDir, 0755, true);

        $index = 1;
        $successCount = 0;
        $savedPaths = [];

        foreach ($imgDoms as $imgDom) {
            // Prefer data-src (real URL when lazy-loaded), fall back to src.
            $dataSrc = trim($imgDom->getAttribute('data-src') ?: '');
            $src     = trim($imgDom->getAttribute('src') ?: '');
            $url     = $dataSrc ?: $src;

            // Skip base64 placeholder gifs used by lazy-load.
            if (!$url || str_starts_with($url, 'data:')) continue;

            $ext = $this->getImageExtension($url);
            $pageName = str_pad($index, 2, '0', STR_PAD_LEFT) . '.' . $ext;

            echo "  Downloading page {$index}: " . substr($url, 0, 80) . "...\n";

            $imageData = $this->fetchImageData($url, 'https://submanhwa.com/');
            if (!$imageData) {
                echo "  FAILED: page {$index}\n";
                $index++;
                continue;
            }

            $finalName = $this->saveAndOptimizeImage($imageData, $chapterDir, $pageName);

            $this->db->table('page')->insert([
                'slug'       => $index,
                'image'      => $finalName,
                'external'   => 0,
                'chapter_id' => $chapter->id,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $savedPaths[] = $chapterDir . $finalName;
            $successCount++;
            echo "  OK: {$manga->name} - Chapter {$chapter->number} - Page: {$finalName}\n";
            $index++;
        }

        $this->applyBannerToFiles($savedPaths);

        $this->db->table('chapter')->where('id', $chapter->id)->update([
            'is_crawling' => 0,
            'is_show'     => 1,
        ]);
        $this->updateMangaLatestChapters($chapter->manga_id);

        echo "  Completed: {$successCount} pages downloaded.\n";
    }

    /**
     * POST request via curl with proxy
     */
    private function fetchPost(string $url, array $data, string $referer = ''): string
    {
        if (!is_safe_remote_url($url)) {
            echo "Blocked non-public URL: {$url}\n";
            return '';
        }

        $proxy = $this->getRandomProxy();
        $agents = [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        ];

        $ch = curl_init($url);
        harden_curl($ch);
        if ($proxy) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, $agents[0]);
        curl_setopt($ch, CURLOPT_REFERER, $referer ?: $url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            echo "POST Error on {$url} - code:{$httpCode} err:{$err}\n";
            return '';
        }

        return $response;
    }

    /**
     * Insert authors or artists into author + author_manga tables
     */
    private function insertAuthorsArtists(int $mangaId, string $names, int $type): void
    {
        $list = array_filter(array_map('trim', explode(',', $names)));
        foreach ($list as $name) {
            if (!$name) continue;
            $existing = $this->db->table('author')->where('name', $name)->get()->getRow();
            if ($existing) {
                $authorId = $existing->id;
            } else {
                $this->db->table('author')->insert(['name' => $name, 'slug' => $this->slugify($name)]);
                $authorId = $this->db->insertID();
            }
            $this->db->table('author_manga')->insert([
                'manga_id'  => $mangaId,
                'author_id' => $authorId,
                'type'      => $type,
            ]);
        }
    }

    // =========================================================================
    // CRAWL LOGIC - CHAPTER IMAGES
    // =========================================================================

    /**
     * Crawl a single chapter from manga18fx
     */
    private function crawlChapterFromManga18fx(object $chapter, object $manga): void
    {
        $html = $this->fetchUrl($chapter->source_url, 'https://manga18fx.com');
        if (!$html) {
            echo "  Failed to fetch page.\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);
        $readContent = $dom->find('.read-content');

        if (!isset($readContent[0])) {
            echo "  No .read-content found.\n";
            return;
        }

        // Set crawling status
        $this->db->table('chapter')->where('id', $chapter->id)->update(['is_crawling' => 1]);

        // Prepare chapter directory
        $chapterDir = $this->savePath . $manga->slug . '/chapters/' . $chapter->slug . '/';
        @mkdir($chapterDir, 0755, true);

        $imgDoms = $readContent[0]->find('img');
        $index = 1;
        $successCount = 0;
        $savedPaths = [];

        foreach ($imgDoms as $imgDom) {
            $src = trim($imgDom->getAttribute('src') ?: $imgDom->src ?? '');
            if (!$src) continue;

            $ext = $this->getImageExtension($src);
            $pageName = str_pad($index, 2, '0', STR_PAD_LEFT) . '.' . $ext;

            echo "  Downloading page {$index}: " . substr($src, 0, 80) . "...\n";

            $imageData = $this->fetchImageData($src, 'https://manga18fx.com/');
            if (!$imageData) {
                echo "  FAILED: page {$index}\n";
                $index++;
                continue;
            }

            // Save and optimize image
            $finalName = $this->saveAndOptimizeImage($imageData, $chapterDir, $pageName);

            // Insert page record
            $this->db->table('page')->insert([
                'slug'       => $index,
                'image'      => $finalName,
                'external'   => 0,
                'chapter_id' => $chapter->id,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $savedPaths[] = $chapterDir . $finalName;
            $successCount++;
            echo "  OK: {$manga->name} - Chapter {$chapter->number} - Page: {$finalName}\n";
            $index++;
        }

        // Apply banner to first/last actual saved page (preserves crawl order)
        $this->applyBannerToFiles($savedPaths);

        // Mark as done
        $this->db->table('chapter')->where('id', $chapter->id)->update([
            'is_crawling' => 0,
            'is_show'     => 1,
        ]);

        // Update manga latest chapter info
        $this->updateMangaLatestChapters($chapter->manga_id);

        echo "  Completed: {$successCount} pages downloaded.\n";
    }

    /**
     * Crawl chapter images from MangaDistrict
     * Selector: .reading-content img (data-src or src)
     */
    private function crawlChapterFromMangaDistrict(object $chapter, object $manga): void
    {
        $html = $this->fetchUrl($chapter->source_url, 'https://mangadistrict.com');
        if (!$html) {
            echo "  Failed to fetch mangadistrict page.\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);

        // MangaDistrict uses .reading-content or .entry-content for chapter images
        $container = $dom->find('.reading-content', 0) ?: $dom->find('.entry-content', 0);
        if (!$container) {
            echo "  No reading content found.\n";
            return;
        }

        $imgDoms = $container->find('img');
        if (empty($imgDoms) || count($imgDoms) === 0) {
            echo "  No images found in reading content.\n";
            return;
        }

        // Set crawling status
        $this->db->table('chapter')->where('id', $chapter->id)->update(['is_crawling' => 1]);

        // Prepare chapter directory
        $chapterDir = $this->savePath . $manga->slug . '/chapters/' . $chapter->slug . '/';
        @mkdir($chapterDir, 0755, true);

        $index = 1;
        $successCount = 0;
        $savedPaths = [];
        $skippedFirstHeader = false;
        $seen = []; // dedupe: mangadistrict emits <img data-src=X> + <noscript><img src=X></noscript>

        foreach ($imgDoms as $imgDom) {
            $src = trim($imgDom->getAttribute('data-src') ?: $imgDom->getAttribute('src') ?: '');
            if (!$src || str_starts_with($src, 'data:')) continue;
            if (str_contains($src, 'logo') || str_contains($src, 'icon')) continue;

            // MangaDistrict: skip the very first image (site header/disclaimer)
            if (!$skippedFirstHeader) {
                $skippedFirstHeader = true;
                echo "  Skipped first image (mangadistrict header): " . substr($src, 0, 80) . "...\n";
                continue;
            }

            // Skip if we already downloaded this exact URL (noscript fallback)
            if (isset($seen[$src])) continue;
            $seen[$src] = true;

            $ext = $this->getImageExtension($src);
            $pageName = str_pad($index, 2, '0', STR_PAD_LEFT) . '.' . $ext;

            echo "  Downloading page {$index}: " . substr($src, 0, 80) . "...\n";

            $imageData = $this->fetchImageData($src, 'https://mangadistrict.com/');
            if (!$imageData) {
                echo "  FAILED: page {$index}\n";
                $index++;
                continue;
            }

            // Save and optimize image
            $finalName = $this->saveAndOptimizeImage($imageData, $chapterDir, $pageName);

            // Insert page record
            $this->db->table('page')->insert([
                'slug'       => $index,
                'image'      => $finalName,
                'external'   => 0,
                'chapter_id' => $chapter->id,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $savedPaths[] = $chapterDir . $finalName;
            $successCount++;
            echo "  OK: {$manga->name} - Chapter {$chapter->number} - Page: {$finalName}\n";
            $index++;
        }

        // Apply banner to first/last actual saved page (preserves crawl order)
        $this->applyBannerToFiles($savedPaths);

        // Mark as done
        $this->db->table('chapter')->where('id', $chapter->id)->update([
            'is_crawling' => 0,
            'is_show'     => 1,
        ]);

        // Update manga latest chapter info
        $this->updateMangaLatestChapters($chapter->manga_id);

        echo "  Completed: {$successCount} pages downloaded.\n";
    }

    // =========================================================================
    // CRAWL LOGIC - NEW MANGA + CHAPTERS
    // =========================================================================

    /**
     * Crawl a new manga from manga18fx
     */
    private function crawlNewManga(array $item, string $sourceUrl, int $paged): void
    {
        if (!($item['is_18'] ?? 0)) {
            echo "Skip non-18+: {$item['title']}\n";
            return;
        }

        $html = $this->fetchUrl($sourceUrl, 'https://manga18fx.com');
        if (!$html) {
            echo "  FAIL: could not fetch manga page\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);
        $data = $this->parseMangaPage($dom);
        $chapters = $this->parseChapterList($dom);

        echo "  Parsed: {$data['name']} | Chapters: " . count($chapters) . "\n";

        // Check if manga with same name exists
        $existByName = $this->findMangaByName($data['name']);
        if ($existByName) {
            $this->db->table('manga')->where('id', $existByName->id)->update([
                'from_manga18fx' => $existByName->from_manga18fx . ',' . $sourceUrl . ',',
                '_authors'       => $data['author'],
                '_artists'       => $data['artist'],
                'summary'        => $data['summary'],
                'is_public'      => $paged == 1 ? 1 : $existByName->is_public,
            ]);
            echo "  EXISTS by name: #{$existByName->id} - updated link\n";
            return;
        }

        // Create new manga
        $slug = $this->slugify($data['name']);
        $existSlug = $this->db->table('manga')->where('slug', $slug)->countAllResults();
        if ($existSlug > 0) {
            $slug .= '-' . time();
        }

        $mangaId = $this->db->table('manga')->insert([
            'name'           => $data['name'],
            'otherNames'     => $data['otherNames'],
            'from_manga18fx' => $sourceUrl . ',',
            'is_public'      => $paged == 1 ? 1 : 0,
            'cover'          => 1,
            'user_id'        => 1,
            'status_id'      => 1,
            'slug'           => $slug,
            '_authors'       => $data['author'],
            '_artists'       => $data['artist'],
            'summary'        => $data['summary'],
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
        $mangaId = $this->db->insertID();

        // Download cover
        if ($data['image']) {
            $this->downloadCoverFrom($slug, $data['image']);
        }

        // Insert categories
        $this->insertCategories($mangaId, $data['categories']);

        // Insert chapters
        $inserted = 0;
        foreach ($chapters as $chUrl) {
            if ($this->insertChapterFromUrl($mangaId, $chUrl)) {
                $inserted++;
            }
        }

        echo "  CREATED: manga #{$mangaId} - {$data['name']} ({$slug}) | {$inserted} chapters\n";
    }

    /**
     * Crawl new chapters for existing manga
     */
    private function crawlNewChaptersForManga(object $manga, array $item, int $paged): void
    {
        if (!$manga->is_public) {
            echo "  SKIP: not public\n";
            return;
        }

        $lastChapter = $item['last_chapter'] ?? '';
        if (!$lastChapter) {
            echo "  SKIP: no last chapter info\n";
            return;
        }

        $chapNumber = $this->extractChapterNumber($lastChapter);
        if ($chapNumber <= 0) {
            echo "  SKIP: can't parse chapter number from '{$lastChapter}'\n";
            return;
        }

        if ($chapNumber <= floatval($manga->chapter_1)) {
            echo "  UP TO DATE (source:{$chapNumber} <= db:{$manga->chapter_1})\n";
            return;
        }

        echo "  NEW CHAPTERS: source has {$chapNumber}, db has {$manga->chapter_1}\n";

        $html = $this->fetchUrl('https://manga18fx.com' . $item['source'], 'https://manga18fx.com');
        if (!$html) {
            echo "  FAIL: could not fetch manga page\n";
            return;
        }

        $dom = HtmlDomParser::str_get_html($html);
        $chapters = $this->parseChapterList($dom);

        $inserted = 0;
        foreach ($chapters as $chUrl) {
            if ($this->insertChapterFromUrl($manga->id, $chUrl)) {
                $inserted++;
            }
        }
        if ($inserted > 0) {
            echo "  Added {$inserted} new chapters for: {$manga->name}\n";
        } else {
            echo "  No new chapters to insert (all exist)\n";
        }
    }

    // =========================================================================
    // PARSERS
    // =========================================================================

    /**
     * Parse manga detail page
     */
    private function parseMangaPage($dom): array
    {
        $data = [
            'name'        => '',
            'otherNames'  => '',
            'author'      => '',
            'artist'      => '',
            'summary'     => '',
            'image'       => '',
            'categories'  => [],
        ];

        $clean = fn($s) => trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($s))));

        $titleEl = $dom->find('.post-title h1', 0);
        if ($titleEl) $data['name'] = $clean($titleEl->innertext);

        $contentItems = $dom->find('.post-content_item .summary-content');
        if (isset($contentItems[1])) $data['otherNames'] = $clean($contentItems[1]->innertext);
        if (isset($contentItems[2])) $data['author'] = $clean($contentItems[2]->innertext);
        if (isset($contentItems[3])) $data['artist'] = $clean($contentItems[3]->innertext);
        if (isset($contentItems[4])) {
            $cats = $clean($contentItems[4]->innertext);
            $data['categories'] = array_filter(array_map('trim', explode(',', $cats)));
        }

        $summaryEl = $dom->find('.dsct', 0);
        if ($summaryEl) $data['summary'] = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($summaryEl->plaintext))));

        $imgEl = $dom->find('.summary_image img', 0);
        if ($imgEl) {
            $data['image'] = $imgEl->getAttribute('data-src') ?: $imgEl->getAttribute('src') ?: '';
        }

        return $data;
    }

    /**
     * Parse chapter list from manga page
     */
    private function parseChapterList($dom): array
    {
        $chapters = [];
        $links = $dom->find('.a-h a');
        foreach ($links as $a) {
            $href = trim($a->href ?? '');
            if (!$href) continue;
            if (!str_starts_with($href, 'http')) {
                $href = 'https://manga18fx.com' . $href;
            }
            $chapters[] = $href;
        }
        return $chapters;
    }

    /**
     * Get latest manga list from a page
     */
    private function getLatestManga(string $url): array
    {
        $html = $this->fetchUrl($url, 'https://manga18fx.com/');
        if (!$html) return [];

        $dom = HtmlDomParser::str_get_html($html);
        $items = $dom->find('.page-item');
        $list = [];

        foreach ($items as $item) {
            $manga = ['is_18' => 0, 'source' => '', 'title' => '', 'last_chapter' => ''];

            if (count($item->find('.adult-badges')) > 0) {
                $manga['is_18'] = 1;
            }

            $link = $item->find('.tt a', 0);
            if ($link) {
                $manga['source'] = trim($link->href);
                $manga['title'] = trim(preg_replace('/\s+/', ' ', html_entity_decode($link->plaintext)));
            }

            $chapterLink = $item->find('.list-chapter .chapter a', 0);
            if ($chapterLink) {
                $manga['last_chapter'] = trim($chapterLink->href);
            }

            if ($manga['source']) {
                $list[] = $manga;
            }
        }
        return $list;
    }

    // =========================================================================
    // HELPERS - DB
    // =========================================================================

    private function findMangaByLink(string $href): ?object
    {
        return $this->db->table('manga')->like('from_manga18fx', $href . ',')->get()->getRow();
    }

    private function findMangaByName(string $name): ?object
    {
        return $this->db->table('manga')
            ->where('name', $name)
            ->get()->getRow();
    }

    /**
     * Find a manga whose from_manga18fx (a CSV of source URLs) contains an
     * entry ending with the given slug. We require a delimiter right after
     * the slug so '/save-diary' does NOT also match '/save-diary-raw'.
     * Common delimiters in stored URLs are '/' (trailing slash), ',' (CSV
     * separator) and '?' (query string).
     */
    private function findMangaByUrlSlug(string $urlSlug): ?object
    {
        $urlSlug = trim($urlSlug);
        if ($urlSlug === '') return null;
        return $this->db->table('manga')
            ->groupStart()
                ->like('from_manga18fx', '/' . $urlSlug . '/')
                ->orLike('from_manga18fx', '/' . $urlSlug . ',')
                ->orLike('from_manga18fx', '/' . $urlSlug . '?')
            ->groupEnd()
            ->get()->getRow();
    }

    /**
     * Insert chapter from URL, returns true if inserted
     */
    private function insertChapterFromUrl(int $mangaId, string $url): bool
    {
        $number = $this->extractChapterNumber($url);
        if ($number <= 0) return false;

        // Check if already exists
        $exists = $this->db->table('chapter')
            ->where('number', $number)
            ->where('manga_id', $mangaId)
            ->countAllResults();
        if ($exists > 0) return false;

        $this->db->table('chapter')->insert([
            'slug'        => $this->slugify('chapter-' . $number),
            'name'        => 'Chapter ' . $number,
            'number'      => $number,
            'volume'      => 0,
            'manga_id'    => $mangaId,
            'user_id'     => 1,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
            'view'        => 0,
            'is_show'     => 0,
            'is_crawling' => 0,
            'source_url'  => $url,
        ]);

        $id = $this->db->insertID();
        if ($id > 0) {
            echo "  + Chapter {$number}\n";
            return true;
        }
        return false;
    }

    private function insertCategories(int $mangaId, array $categories): void
    {
        foreach ($categories as $catName) {
            $catName = trim($catName);
            if (!$catName) continue;
            $cat = $this->db->table('category')->like('name', $catName)->get()->getRow();
            if ($cat) {
                $this->db->table('category_manga')->insert([
                    'manga_id'    => $mangaId,
                    'category_id' => $cat->id,
                ]);
            }
        }
    }

    /**
     * Parse source_url of a chapter, insert pages as external=1, return pages
     */
    private function parseAndInsertExternalPages(object $chapter): array
    {
        $referer = 'https://manga18fx.com/';
        if (str_contains($chapter->source_url, 'mangadistrict')) {
            $referer = 'https://mangadistrict.com/';
        }

        $html = $this->fetchUrl($chapter->source_url, $referer);
        if (!$html) {
            echo "  Failed to fetch source_url.\n";
            return [];
        }

        $dom = HtmlDomParser::str_get_html($html);

        // manga18fx
        $readContent = $dom->find('.read-content');
        if (!isset($readContent[0])) {
            // mangadistrict
            $readContent = $dom->find('.reading-content');
        }
        if (!isset($readContent[0])) {
            echo "  No read content found.\n";
            return [];
        }

        $imgDoms = $readContent[0]->find('img');
        $index = 1;
        $pages = [];
        $isMangaDistrict = str_contains($chapter->source_url, 'mangadistrict');
        $skippedFirstHeader = false;

        foreach ($imgDoms as $imgDom) {
            $src = trim($imgDom->getAttribute('data-src') ?: $imgDom->getAttribute('src') ?: '');
            if (!$src || str_contains($src, 'loading') || str_contains($src, 'logo')) continue;

            // MangaDistrict: skip the very first image (site header / disclaimer)
            if ($isMangaDistrict && !$skippedFirstHeader) {
                $skippedFirstHeader = true;
                echo "  Skipped first image (mangadistrict header): " . substr($src, 0, 60) . "\n";
                continue;
            }

            $this->db->table('page')->insert([
                'slug'       => $index,
                'image'      => $src,
                'external'   => 1,
                'chapter_id' => $chapter->id,
                'manga_id'   => $chapter->manga_id,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $page = new \stdClass();
            $page->id = $this->db->insertID();
            $page->slug = $index;
            $page->image = $src;
            $page->external = 1;
            $pages[] = $page;

            echo "  Inserted external page {$index}: " . substr($src, 0, 60) . "\n";
            $index++;
        }

        echo "  Total pages inserted: " . count($pages) . "\n";
        return $pages;
    }

    /**
     * Update manga latest chapter info (chapter_1, chapter_2, etc.)
     */
    private function updateMangaLatestChapters(int $mangaId): void
    {
        $chapters = $this->db->query(
            "SELECT number as chapter_number, name as chapter_name, slug as chapter_slug,
                    created_at as chapter_created_at, flag as chapter_flag
             FROM chapter
             WHERE manga_id = ? AND is_show = 1
             ORDER BY CAST(number AS DECIMAL(10,2)) DESC
             LIMIT 3",
            [$mangaId]
        )->getResult();

        if (empty($chapters)) return;

        $update = [
            'chapter_1'   => floatval($chapters[0]->chapter_number),
            'chap_1_slug' => $chapters[0]->chapter_slug,
            'flag_chap_1' => $chapters[0]->chapter_flag ?? '',
            'time_chap_1' => strtotime($chapters[0]->chapter_created_at),
            'update_at'   => time(),
        ];

        if (isset($chapters[1])) {
            $update['chapter_2']   = floatval($chapters[1]->chapter_number);
            $update['chap_2_slug'] = $chapters[1]->chapter_slug;
            $update['flag_chap_2'] = $chapters[1]->chapter_flag ?? '';
            $update['time_chap_2'] = strtotime($chapters[1]->chapter_created_at);
        }

        $this->db->table('manga')->where('id', $mangaId)->update($update);
    }

    // =========================================================================
    // HELPERS - HTTP
    // =========================================================================

    /**
     * Get a random proxy from env config
     */
    private function getRandomProxy(): string
    {
        $ips = env('CURL_PROXY_IPS', '');
        if (!$ips) return '';
        $ipList = array_filter(array_map('trim', explode(',', $ips)));
        if (empty($ipList)) return '';

        $ip   = $ipList[array_rand($ipList)];
        $user = env('CURL_PROXY_USER', '');
        $pass = env('CURL_PROXY_PASS', '');
        $port = env('CURL_PROXY_PORT', '50100');

        return "http://{$user}:{$pass}@{$ip}:{$port}";
    }

    /**
     * Fetch URL content via curl with proxy support
     */
    private function fetchUrl(string $url, string $referer = ''): string
    {
        if (!is_safe_remote_url($url)) {
            echo "Blocked non-public URL: {$url}\n";
            return '';
        }

        $agents = [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0',
        ];

        $proxy = $this->getRandomProxy();

        $ch = curl_init($url);
        harden_curl($ch);
        if ($proxy) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, $agents[array_rand($agents)]);
        curl_setopt($ch, CURLOPT_REFERER, $referer ?: $url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            echo "HTTP Error on {$url} - code:{$httpCode} err:{$err}\n";
            return '';
        }

        return $response;
    }

    /**
     * Fetch raw image data via curl with proxy
     */
    /**
     * Save image data to file, optimize to target < 1MB
     * Always converts to WebP. Resizes if needed to hit target.
     */
    private function saveAndOptimizeImage(string $imageData, string $savePath, string $filename): string
    {
        $maxWidth    = 720;
        $targetBytes = 1024 * 1024; // 1MB

        // Ensure directory exists with proper permissions
        if (!is_dir($savePath)) {
            @mkdir($savePath, 0755, true);
            if (function_exists('chown') && function_exists('chgrp')) { @chown($savePath, 'www'); @chgrp($savePath, 'www'); }
        }

        $filePath = $savePath . $filename;
        file_put_contents($filePath, $imageData);
        @chmod($filePath, 0644);
        $fileSize = strlen($imageData);
        $sizeKB = $fileSize / 1024;

        // Under 300KB: keep original, already small enough
        if ($sizeKB < 300) {
            return $filename;
        }

        // Try to process with GD
        $info = @getimagesize($filePath);
        if (!$info) return $filename;

        $mime = $info['mime'] ?? '';
        $origW = $info[0];
        $origH = $info[1];

        // Check memory: estimate width * height * 4 bytes * 2 (src + dst)
        $estimatedMemory = $origW * $origH * 4 * 2;
        $memoryLimit = (int) ini_get('memory_limit') * 1024 * 1024;
        $memoryAvailable = $memoryLimit - memory_get_usage(true);
        if ($estimatedMemory > $memoryAvailable * 0.8) {
            echo "    Image {$filename}: too large for GD ({$origW}x{$origH}), skipping optimize\n";
            return $filename;
        }

        $srcImage = null;

        if ($mime === 'image/avif') {
            $converted = convert_avif_to_jpeg($filePath);
            if ($converted !== $filePath) {
                $newFilename = pathinfo($filename, PATHINFO_FILENAME) . '.jpg';
                $newPath = $savePath . $newFilename;
                rename($converted, $newPath);
                $filePath = $newPath;
                $filename = $newFilename;
                $mime = 'image/jpeg';
                $info = @getimagesize($filePath);
                if (!$info) return $filename;
                $origW = $info[0];
                $origH = $info[1];
            } else {
                echo "    Image {$filename}: AVIF not supported, skipping\n";
                return $filename;
            }
        }

        switch ($mime) {
            case 'image/jpeg': $srcImage = @imagecreatefromjpeg($filePath); break;
            case 'image/png':  $srcImage = @imagecreatefrompng($filePath); break;
            case 'image/webp': $srcImage = @imagecreatefromwebp($filePath); break;
            case 'image/gif':  return $filename; // keep GIF as is
        }

        if (!$srcImage) return $filename;

        echo "    Image {$filename}: " . round($sizeKB) . "KB ({$origW}x{$origH}) - optimizing...\n";

        // Step 1: Resize if width > 720px
        $curW = $origW;
        $curH = $origH;
        if ($curW > $maxWidth) {
            $ratio = $maxWidth / $curW;
            $newW = $maxWidth;
            $newH = (int) round($curH * $ratio);
            $resized = imagecreatetruecolor($newW, $newH);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $srcImage, 0, 0, 0, 0, $newW, $newH, $curW, $curH);
            imagedestroy($srcImage);
            $srcImage = $resized;
            $curW = $newW;
            $curH = $newH;
            echo "    Resized: {$origW}x{$origH} -> {$curW}x{$curH}\n";
        }

        // Step 2: Save as WebP, try decreasing quality until under target
        $webpName = pathinfo($filename, PATHINFO_FILENAME) . '.webp';
        $webpPath = $savePath . $webpName;

        foreach ([85, 75, 65, 50] as $quality) {
            imagewebp($srcImage, $webpPath, $quality);
            clearstatcache(true, $webpPath);
            $newSize = filesize($webpPath);
            if ($newSize <= $targetBytes) {
                echo "    -> " . round($newSize / 1024) . "KB (WebP q{$quality})\n";
                break;
            }
        }

        // Step 3: Still over 1MB after q50 — progressively shrink resolution
        clearstatcache(true, $webpPath);
        if (filesize($webpPath) > $targetBytes) {
            foreach ([0.75, 0.5, 0.35] as $scale) {
                $shrinkW = (int) round($curW * $scale);
                $shrinkH = (int) round($curH * $scale);
                if ($shrinkW < 360) break;

                $shrunk = imagecreatetruecolor($shrinkW, $shrinkH);
                imagealphablending($shrunk, false);
                imagesavealpha($shrunk, true);
                imagecopyresampled($shrunk, $srcImage, 0, 0, 0, 0, $shrinkW, $shrinkH, $curW, $curH);

                imagewebp($shrunk, $webpPath, 50);
                imagedestroy($shrunk);
                clearstatcache(true, $webpPath);
                $newSize = filesize($webpPath);

                echo "    Scale {$scale}: {$shrinkW}x{$shrinkH} -> " . round($newSize / 1024) . "KB\n";
                if ($newSize <= $targetBytes) break;
            }
        }

        clearstatcache(true, $webpPath);
        $webpSize = filesize($webpPath);

        // Pick the smallest: WebP or re-encoded JPEG
        $jpegPath = null;
        $jpegSize = PHP_INT_MAX;
        if (in_array($mime, ['image/jpeg', 'image/png'])) {
            $jpegPath = $savePath . pathinfo($filename, PATHINFO_FILENAME) . '_opt.jpg';
            imagejpeg($srcImage, $jpegPath, 72);
            clearstatcache(true, $jpegPath);
            $jpegSize = filesize($jpegPath);
        }

        imagedestroy($srcImage);

        // Choose the smallest output that's still smaller than the original
        if ($webpSize <= $jpegSize && $webpSize < $fileSize) {
            @unlink($filePath);
            if ($jpegPath) @unlink($jpegPath);
            @chmod($webpPath, 0644);
            echo "    Saved: " . round($sizeKB) . "KB -> " . round($webpSize / 1024) . "KB (webp)\n";
            return $webpName;
        }
        if ($jpegPath && $jpegSize < $fileSize) {
            @unlink($filePath);
            @unlink($webpPath);
            $finalJpeg = $savePath . pathinfo($filename, PATHINFO_FILENAME) . '.jpg';
            @rename($jpegPath, $finalJpeg);
            @chmod($finalJpeg, 0644);
            echo "    Saved: " . round($sizeKB) . "KB -> " . round($jpegSize / 1024) . "KB (jpeg q72)\n";
            return pathinfo($filename, PATHINFO_FILENAME) . '.jpg';
        }

        // Neither is smaller — keep original
        @unlink($webpPath);
        if ($jpegPath) @unlink($jpegPath);
        return $filename;
    }

    /**
     * Pick the best referer for downloading an external chapter image.
     *
     * Priority:
     *   1. Use scheme+host from the chapter's source_url (most reliable —
     *      it's the page that actually embeds the image).
     *   2. Fall back to per-host heuristics based on the image URL itself
     *      (covers legacy pages without source_url).
     *   3. Default to manga18fx.
     */
    private function resolveImageReferer(string $imageUrl, string $sourceUrl = ''): string
    {
        if ($sourceUrl !== '') {
            $parts = parse_url($sourceUrl);
            if (!empty($parts['host'])) {
                $scheme = $parts['scheme'] ?? 'https';
                return $scheme . '://' . $parts['host'] . '/';
            }
        }

        $map = [
            'newtoki'       => 'https://newtoki468.com/',
            'manatoki'      => 'https://newtoki468.com/',
            'manread.xyz'   => 'https://manhwaread.com/',
            'manhwaread'    => 'https://manhwaread.com/',
            'mangadistrict' => 'https://mangadistrict.com/',
            'submanhwa'     => 'https://submanhwa.com/',
        ];
        foreach ($map as $needle => $ref) {
            if (str_contains($imageUrl, $needle)) {
                return $ref;
            }
        }
        return 'https://manga18fx.com/';
    }

    /**
     * Normalize an image URL for cURL: parse, re-encode each path segment
     * (decode → rawurlencode) so raw non-ASCII, spaces, `!`, `#`, `&` all get
     * escaped, and already-encoded `%XX` don't get double-encoded.
     */
    private function normalizeImageUrl(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) return $url;

        $out = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
        if (isset($parts['port'])) $out .= ':' . $parts['port'];

        if (isset($parts['path'])) {
            $out .= implode('/', array_map(
                static fn($s) => rawurlencode(rawurldecode($s)),
                explode('/', $parts['path'])
            ));
        }
        if (isset($parts['query']))    $out .= '?' . $parts['query'];
        if (isset($parts['fragment'])) $out .= '#' . $parts['fragment'];
        return $out;
    }

    private function fetchImageData(string $url, string $referer = ''): string
    {
        $proxy = $this->getRandomProxy();

        // Normalize URL so mixed raw/encoded paths (e.g. Korean chars + %20 + !)
        // become a valid HTTP request line.
        $url = $this->normalizeImageUrl($url);
        if (!is_safe_remote_url($url)) {
            echo "    Blocked non-public image URL: {$url}\n";
            return '';
        }

        $ch = curl_init($url);
        harden_curl($ch);
        if ($proxy) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_REFERER, $referer);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $data = curl_exec($ch);
        curl_close($ch);

        if (!$data) {
            return '';
        }

        // Never store a body that is not an image (HTML error page, or any
        // file a hostile source tries to plant under an image name).
        if (!is_image_data($data)) {
            echo "    Rejected non-image response from: {$url}\n";
            return '';
        }

        return $data;
    }

    // =========================================================================
    // HELPERS - FILES & IMAGES
    // =========================================================================

    /**
     * Download and save cover image with thumbnails
     */
    private function downloadCoverFrom(string $slug, string $imageUrl, string $referer = 'https://manga18fx.com/', bool $debug = false): void
    {
        $coverDir = $this->savePath . $slug . '/cover/';
        @mkdir($coverDir, 0755, true);
        if (function_exists('chown') && function_exists('chgrp')) { @chown($coverDir, 'www'); @chgrp($coverDir, 'www'); }

        $imageData = $this->fetchImageData($imageUrl, $referer);
        if (!$imageData) {
            if ($debug) echo "  [DEBUG] fetchImageData returned empty for: {$imageUrl}\n";
            return;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'cover_');
        file_put_contents($tmpFile, $imageData);

        $origTmp = $tmpFile;
        // Normalize to JPEG so CI4 GDHandler can always handle it
        // (covers avif/webp/png/gif from CDNs like mangadistrict).
        $tmpFile = normalize_image_to_jpeg($tmpFile);
        if ($tmpFile === '') {
            $tmpFile = convert_avif_to_jpeg($origTmp); // last-ditch fallback
        }
        $mime = @mime_content_type($tmpFile);
        echo "  Cover: {$imageUrl}\n";
        echo "  Mime after convert: {$mime} (changed: " . ($tmpFile !== $origTmp ? 'yes' : 'no') . ")\n";

        if ($debug) {
            echo "  [DEBUG] tmpFile: {$tmpFile} (" . (is_file($tmpFile) ? filesize($tmpFile) . ' bytes' : 'MISSING') . ")\n";
            echo "  [DEBUG] coverDir: {$coverDir} (writable: " . (is_writable($coverDir) ? 'yes' : 'no') . ")\n";
            echo "  [DEBUG] GD avif: " . (function_exists('imagecreatefromavif') ? 'yes' : 'no')
               . " | GD webp: " . (function_exists('imagecreatefromwebp') ? 'yes' : 'no')
               . " | Imagick: " . (class_exists('Imagick') ? 'yes' : 'no') . "\n";
            $info = @getimagesize($tmpFile);
            echo "  [DEBUG] getimagesize: " . ($info ? "{$info[0]}x{$info[1]} {$info['mime']}" : 'FAILED (not a valid image GD can read)') . "\n";
        }

        try {
            $imgService = \Config\Services::image();
            $imgService->withFile($tmpFile)->resize(250, 350, true, 'height')->save($coverDir . 'cover_250x350.jpg', 90);
            $imgService->withFile($coverDir . 'cover_250x350.jpg')->resize(150, 210, true, 'height')->save($coverDir . 'cover_thumb.jpg', 85);
            $imgService->withFile($coverDir . 'cover_250x350.jpg')->resize(100, 140, true, 'height')->save($coverDir . 'cover_thumb_2.webp', 85);
            echo "  Cover saved OK\n";
        } catch (\Throwable $e) {
            echo "  Cover resize error: {$e->getMessage()}\n";
            if ($debug) {
                log_message('error', 'Cover resize failed: {exception}', ['exception' => $e]);
            }
        }

        @unlink($tmpFile);

        // Fix permissions for web server
        foreach (glob($coverDir . '*') as $f) {
            @chmod($f, 0644);
        }
    }



    // =========================================================================
    // HELPERS - STRING
    // =========================================================================

    /**
     * Extract chapter number from URL
     */
    private function extractChapterNumber(string $url): float
    {
        $parts = explode('/', trim($url, '/'));
        $chapter = end($parts);

        preg_match_all('!\d+!', $chapter, $matches);

        if (isset($matches[0]) && count($matches[0]) == 1) {
            return (float) $matches[0][0];
        } elseif (isset($matches[0]) && count($matches[0]) >= 2) {
            return (float) ($matches[0][0] . '.' . $matches[0][1]);
        }

        return 0;
    }

    /**
     * Get image extension from URL
     */
    private function getImageExtension(string $url): string
    {
        $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (!$ext || !in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'])) {
            return 'jpg';
        }
        return $ext;
    }

    /**
     * True when the URL's host is $domain or one of its subdomains. A substring
     * test is not enough: https://evil.example/mangadistrict.com/ contains it.
     */
    private function urlHostIs(string $url, string $domain): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $host === $domain || str_ends_with($host, '.' . $domain);
    }

    private function slugify(string $text, string $divider = '-'): string
    {
        $text = preg_replace('~[^\pL\d]+~u', $divider, $text);
        $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);
        $text = preg_replace('~[^-\w]+~', '', $text);
        $text = trim($text, $divider);
        $text = preg_replace('~-+~', $divider, $text);
        $text = strtolower($text);
        return $text ?: 'n-a';
    }
}
