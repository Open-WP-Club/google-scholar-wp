<?php

namespace WPScholar\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WPScholar\Shortcode;

/**
 * Testable subclass to expose protected methods
 */
class TestableShortcode extends Shortcode
{
    public function __construct()
    {
        // Skip parent constructor to avoid add_shortcode call
    }

    public function public_sort_publications($publications, $sort_by, $sort_order = 'desc')
    {
        return $this->sort_publications($publications, $sort_by, $sort_order);
    }

    public function public_validate_display_data($data)
    {
        return $this->validate_display_data($data);
    }
}

class ShortcodeTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private TestableShortcode $shortcode;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('wp_unslash')->returnArg();
        Functions\when('sanitize_key')->alias(
            static fn($key) => preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key))
        );

        $this->shortcode = new TestableShortcode();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * Sample publications for sorting tests
     */
    private function getSamplePublications(): array
    {
        return [
            [
                'title' => 'Attention Is All You Need',
                'year' => '2017',
                'citations' => 95000,
            ],
            [
                'title' => 'BERT: Pre-training of Deep Bidirectional Transformers',
                'year' => '2019',
                'citations' => 72000,
            ],
            [
                'title' => 'Deep Residual Learning for Image Recognition',
                'year' => '2016',
                'citations' => 180000,
            ],
        ];
    }

    // --- Sort by year ---

    public function test_sort_by_year_desc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'year', 'desc');

        $this->assertSame('2019', $sorted[0]['year']);
        $this->assertSame('2017', $sorted[1]['year']);
        $this->assertSame('2016', $sorted[2]['year']);
    }

    public function test_sort_by_year_asc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'year', 'asc');

        $this->assertSame('2016', $sorted[0]['year']);
        $this->assertSame('2017', $sorted[1]['year']);
        $this->assertSame('2019', $sorted[2]['year']);
    }

    public function test_sort_by_year_secondary_sort_by_citations_desc(): void
    {
        $pubs = [
            ['title' => 'Paper A', 'year' => '2020', 'citations' => 100],
            ['title' => 'Paper B', 'year' => '2020', 'citations' => 500],
            ['title' => 'Paper C', 'year' => '2020', 'citations' => 300],
        ];
        $sorted = $this->shortcode->public_sort_publications($pubs, 'year', 'desc');

        // Same year, secondary sort by citations descending
        $this->assertSame(500, $sorted[0]['citations']);
        $this->assertSame(300, $sorted[1]['citations']);
        $this->assertSame(100, $sorted[2]['citations']);
    }

    // --- Sort by citations ---

    public function test_sort_by_citations_desc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'citations', 'desc');

        $this->assertSame(180000, $sorted[0]['citations']);
        $this->assertSame(95000, $sorted[1]['citations']);
        $this->assertSame(72000, $sorted[2]['citations']);
    }

    public function test_sort_by_citations_asc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'citations', 'asc');

        $this->assertSame(72000, $sorted[0]['citations']);
        $this->assertSame(95000, $sorted[1]['citations']);
        $this->assertSame(180000, $sorted[2]['citations']);
    }

    public function test_sort_by_citations_secondary_sort_by_year_desc(): void
    {
        $pubs = [
            ['title' => 'Paper A', 'year' => '2018', 'citations' => 500],
            ['title' => 'Paper B', 'year' => '2021', 'citations' => 500],
            ['title' => 'Paper C', 'year' => '2015', 'citations' => 500],
        ];
        $sorted = $this->shortcode->public_sort_publications($pubs, 'citations', 'desc');

        // Same citations, secondary sort by year descending
        $this->assertSame('2021', $sorted[0]['year']);
        $this->assertSame('2018', $sorted[1]['year']);
        $this->assertSame('2015', $sorted[2]['year']);
    }

    // --- Sort by title ---

    public function test_sort_by_title_asc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'title', 'asc');

        $this->assertSame('Attention Is All You Need', $sorted[0]['title']);
        $this->assertSame('BERT: Pre-training of Deep Bidirectional Transformers', $sorted[1]['title']);
        $this->assertSame('Deep Residual Learning for Image Recognition', $sorted[2]['title']);
    }

    public function test_sort_by_title_desc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'title', 'desc');

        $this->assertSame('Deep Residual Learning for Image Recognition', $sorted[0]['title']);
        $this->assertSame('BERT: Pre-training of Deep Bidirectional Transformers', $sorted[1]['title']);
        $this->assertSame('Attention Is All You Need', $sorted[2]['title']);
    }

    public function test_sort_by_title_case_insensitive(): void
    {
        $pubs = [
            ['title' => 'zebra paper', 'year' => '2020', 'citations' => 10],
            ['title' => 'Alpha Paper', 'year' => '2020', 'citations' => 20],
            ['title' => 'beta paper', 'year' => '2020', 'citations' => 30],
        ];
        $sorted = $this->shortcode->public_sort_publications($pubs, 'title', 'asc');

        $this->assertSame('Alpha Paper', $sorted[0]['title']);
        $this->assertSame('beta paper', $sorted[1]['title']);
        $this->assertSame('zebra paper', $sorted[2]['title']);
    }

    public function test_sort_by_title_case_insensitive_cyrillic(): void
    {
        $pubs = [
            ['title' => 'Ядро на системата', 'year' => '2020', 'citations' => 10],
            ['title' => 'агент за търсене', 'year' => '2020', 'citations' => 20],
            ['title' => 'Бета версия', 'year' => '2020', 'citations' => 30],
        ];
        $sorted = $this->shortcode->public_sort_publications($pubs, 'title', 'asc');

        $this->assertSame(
            ['агент за търсене', 'Бета версия', 'Ядро на системата'],
            array_column($sorted, 'title')
        );
    }

    // --- Sort edge cases ---

    public function test_sort_empty_array_unchanged(): void
    {
        $result = $this->shortcode->public_sort_publications([], 'year', 'desc');
        $this->assertSame([], $result);
    }

    public function test_sort_invalid_field_returns_input(): void
    {
        $pubs = $this->getSamplePublications();
        $result = $this->shortcode->public_sort_publications($pubs, 'invalid_field', 'desc');
        $this->assertCount(3, $result);
    }

    public function test_sort_invalid_order_defaults_to_desc(): void
    {
        $pubs = $this->getSamplePublications();
        $sorted = $this->shortcode->public_sort_publications($pubs, 'year', 'invalid');

        // Should default to desc
        $this->assertSame('2019', $sorted[0]['year']);
        $this->assertSame('2017', $sorted[1]['year']);
        $this->assertSame('2016', $sorted[2]['year']);
    }

    public function test_sort_missing_fields_dont_crash(): void
    {
        $pubs = [
            ['title' => 'Paper A'],
            ['title' => 'Paper B', 'year' => '2020', 'citations' => 100],
        ];
        $sorted = $this->shortcode->public_sort_publications($pubs, 'year', 'desc');
        $this->assertCount(2, $sorted);
    }

    // --- validate_display_data ---

    public function test_validate_valid_data(): void
    {
        $data = [
            'name' => 'John Researcher',
            'publications' => [['title' => 'A Paper']],
            'citations' => ['total' => 100, 'h_index' => 5],
        ];
        $this->assertTrue($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_non_array_returns_false(): void
    {
        $this->assertFalse($this->shortcode->public_validate_display_data('not an array'));
    }

    public function test_validate_missing_name_returns_false(): void
    {
        $data = [
            'publications' => [],
            'citations' => ['total' => 0],
        ];
        $this->assertFalse($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_empty_name_returns_false(): void
    {
        $data = [
            'name' => '',
            'publications' => [],
            'citations' => ['total' => 0],
        ];
        $this->assertFalse($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_missing_publications_returns_false(): void
    {
        $data = [
            'name' => 'John',
            'citations' => ['total' => 0],
        ];
        $this->assertFalse($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_publications_not_array_returns_false(): void
    {
        $data = [
            'name' => 'John',
            'publications' => 'not an array',
            'citations' => ['total' => 0],
        ];
        $this->assertFalse($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_missing_citations_returns_false(): void
    {
        $data = [
            'name' => 'John',
            'publications' => [],
        ];
        $this->assertFalse($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_citations_not_array_returns_false(): void
    {
        $data = [
            'name' => 'John',
            'publications' => [],
            'citations' => 'not an array',
        ];
        $this->assertFalse($this->shortcode->public_validate_display_data($data));
    }

    public function test_validate_empty_publications_is_valid(): void
    {
        $data = [
            'name' => 'John',
            'publications' => [],
            'citations' => ['total' => 0],
        ];
        $this->assertTrue($this->shortcode->public_validate_display_data($data));
    }

    // ==========================================
    // render_profile() end to end
    // ==========================================

    /**
     * Stub WordPress for a full shortcode render and return the output.
     * failOnWarning makes any "Undefined array key" warning fail the test.
     */
    private function renderProfile(array $options, array $data, array $atts = []): string
    {
        Functions\stubEscapeFunctions();
        Functions\stubTranslationFunctions();
        Functions\when('add_shortcode')->justReturn(true);
        Functions\when('add_action')->justReturn(true);
        Functions\when('wp_enqueue_style')->justReturn(true);
        Functions\when('wp_enqueue_script')->justReturn(true);
        Functions\when('sanitize_text_field')->returnArg();
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('remove_query_arg')->justReturn('https://example.com/page/');
        Functions\when('add_query_arg')->alias(function ($key, $value, $url) {
            return $url . '?' . $key . '=' . $value;
        });
        Functions\when('shortcode_atts')->alias(function ($defaults, $atts) {
            return array_merge($defaults, (array) $atts);
        });
        Functions\when('get_option')->alias(function ($name, $default = false) use ($options, $data) {
            switch ($name) {
                case 'scholar_profile_settings':
                    return $options;
                case 'scholar_profile_data':
                    return $data;
                case 'scholar_profile_data_status':
                    return ['status' => 'success', 'message' => '', 'timestamp' => time(), 'consecutive_failures' => 0];
                case 'scholar_profile_last_update':
                    return time();
            }
            return $default;
        });

        return (new Shortcode())->render_profile($atts);
    }

    private function minimalProfileData(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Jane Doe',
            'affiliation' => 'Example University',
            'avatar' => '',
            'interests' => [],
            'citations' => ['total' => 0],
            'coauthors' => [],
            'publications' => [],
        ], $overrides);
    }

    public function test_render_with_only_profile_id_saved_shows_all_sections(): void
    {
        // Display toggles missing from the stored settings must default to
        // shown, without "Undefined array key" warnings.
        $html = $this->renderProfile(
            ['profile_id' => 'ABCDEFGHIJKL'],
            $this->minimalProfileData(['publications' => [['title' => 'Paper One', 'year' => '2024', 'citations' => 3]]])
        );

        $this->assertStringContainsString('Jane Doe', $html);
        $this->assertStringContainsString('Paper One', $html);
    }

    public function test_render_tolerates_publications_with_missing_fields(): void
    {
        $html = $this->renderProfile(
            ['profile_id' => 'ABCDEFGHIJKL'],
            $this->minimalProfileData(['publications' => [['title' => 'Legacy Paper']]])
        );

        $this->assertStringContainsString('Legacy Paper', $html);
        $this->assertStringContainsString('data-citations="0"', $html);
    }

    public function test_render_respects_disabled_sections(): void
    {
        $html = $this->renderProfile(
            ['profile_id' => 'ABCDEFGHIJKL', 'show_info' => '0', 'show_publications' => '0', 'show_coauthors' => '0', 'show_avatar' => '0'],
            $this->minimalProfileData(['publications' => [['title' => 'Hidden Paper']]])
        );

        $this->assertStringNotContainsString('Hidden Paper', $html);
        $this->assertStringNotContainsString('scholar-profile-info', $html);
    }

    public function test_render_metrics_with_partial_citation_data(): void
    {
        $html = $this->renderProfile(
            ['profile_id' => 'ABCDEFGHIJKL'],
            $this->minimalProfileData(['citations' => ['total' => 1234, 'h_index' => 7]])
        );

        $this->assertStringContainsString('scholar-metrics', $html);
        $this->assertStringContainsString('1,234', $html);
    }

    public function test_render_hides_metrics_when_all_zero(): void
    {
        $html = $this->renderProfile(['profile_id' => 'ABCDEFGHIJKL'], $this->minimalProfileData());

        $this->assertStringNotContainsString('scholar-metrics', $html);
    }

    public function test_render_without_publications_reports_a_single_page(): void
    {
        $html = $this->renderProfile(['profile_id' => 'ABCDEFGHIJKL'], $this->minimalProfileData());

        preg_match('/data-pagination="([^"]+)"/', $html, $m);
        $pagination = json_decode(html_entity_decode($m[1]), true);
        $this->assertSame(1, $pagination['current_page']);
        $this->assertSame(1, $pagination['total_pages']);
    }

    public function test_render_unregistered_profile_shows_not_configured_message(): void
    {
        $html = $this->renderProfile(['profile_id' => 'ABCDEFGHIJKL'], $this->minimalProfileData(), ['profile_id' => 'SOMEONEELSE1']);

        $this->assertStringContainsString('not configured', $html);
    }

    public function test_render_applies_sort_from_url_across_all_pages(): void
    {
        // scholar-sorting.js writes the visitor's sort into the URL and tells
        // them to reload "to sort all publications" - the shortcode must
        // honor it, sorting before pagination.
        $publications = [];
        for ($i = 1; $i <= 25; $i++) {
            $publications[] = ['title' => "Paper $i", 'year' => (string) (2000 + $i), 'citations' => $i];
        }

        $_GET = ['scholar_sort_by' => 'citations', 'scholar_sort_order' => 'desc'];
        try {
            $html = $this->renderProfile(
                ['profile_id' => 'ABCDEFGHIJKL'],
                $this->minimalProfileData(['publications' => $publications]),
                ['per_page' => 20]
            );
        } finally {
            $_GET = [];
        }

        // First page starts with the most cited paper, which was last in storage.
        $this->assertLessThan(strpos($html, 'Paper 24<'), strpos($html, 'Paper 25<'));
        $this->assertStringNotContainsString('Paper 1<', $html);
    }

    public function test_render_ignores_invalid_url_sort(): void
    {
        $_GET = ['scholar_sort_by' => 'evil', 'scholar_sort_order' => 'asc'];
        try {
            $html = $this->renderProfile(
                ['profile_id' => 'ABCDEFGHIJKL'],
                $this->minimalProfileData(['publications' => [['title' => 'B'], ['title' => 'A']]])
            );
        } finally {
            $_GET = [];
        }

        $this->assertLessThan(strpos($html, '>A<'), strpos($html, '>B<'));
    }

    public function test_render_uses_h2_for_profile_name(): void
    {
        // The page's own title is the <h1>; the embedded profile must not add a second one.
        $html = $this->renderProfile(['profile_id' => 'ABCDEFGHIJKL'], $this->minimalProfileData());

        $this->assertStringNotContainsString('<h1', $html);
        $this->assertStringContainsString('<h2 class="scholar-profile-name">Jane Doe</h2>', $html);
    }
}
