<?php

namespace Tests\Unit\Services\News;

use App\Services\News\FreeNewsService;
use App\Services\News\GdeltSource;
use App\Services\News\GoogleNewsSource;
use App\Services\News\GoogleNewsUrlDecoder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class FreeNewsServiceTest extends TestCase
{
    private GoogleNewsSource $googleSource;
    private GdeltSource $gdeltSource;
    private GoogleNewsUrlDecoder $urlDecoder;
    private FreeNewsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->googleSource = Mockery::mock(GoogleNewsSource::class);
        $this->gdeltSource = Mockery::mock(GdeltSource::class);
        $this->urlDecoder = Mockery::mock(GoogleNewsUrlDecoder::class);
        $this->service = new FreeNewsService($this->googleSource, $this->gdeltSource, $this->urlDecoder);
        $this->travelTo(Carbon::parse('2024-01-16 12:00:00'));
        Sleep::fake();
        Http::fake(['*' => Http::response($this->readableHtml(), 200)]);
        config(['services.news.max_enrich' => 10]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // getName

    public function test_get_name_returns_free_news(): void
    {
        $this->assertSame('FreeNews', $this->service->getName());
    }

    // getSearchQueryLimit

    public function test_get_search_query_limit_returns_400(): void
    {
        $this->assertSame(400, $this->service->getSearchQueryLimit());
    }

    // generateSearchQuery

    public function test_generate_search_query_wraps_words_in_parentheses_with_or_operator(): void
    {
        $result = $this->service->generateSearchQuery(['lion', 'lions', 'lioness'], []);

        $this->assertSame('(lion OR lions OR lioness)', $result);
    }

    public function test_generate_search_query_appends_single_word_exclude_with_exclamation(): void
    {
        $result = $this->service->generateSearchQuery(['lion'], ['horoscope']);

        $this->assertSame('(lion) !horoscope', $result);
    }

    public function test_generate_search_query_appends_multiple_excludes(): void
    {
        $result = $this->service->generateSearchQuery(['lion', 'lions'], ['horoscope', 'astrology']);

        $this->assertSame('(lion OR lions) !horoscope !astrology', $result);
    }

    public function test_generate_search_query_quotes_multi_word_exclude(): void
    {
        $result = $this->service->generateSearchQuery(['lion'], ['sea lion']);

        $this->assertSame('(lion) !"sea lion"', $result);
    }

    public function test_generate_search_query_quotes_multi_word_excludes_and_leaves_single_word_unquoted(): void
    {
        $result = $this->service->generateSearchQuery(['lion'], ['horoscope', 'sea lion', 'circus act']);

        $this->assertSame('(lion) !horoscope !"sea lion" !"circus act"', $result);
    }

    public function test_generate_search_query_with_single_word_produces_correct_format(): void
    {
        $result = $this->service->generateSearchQuery(['ukraine'], []);

        $this->assertSame('(ukraine)', $result);
    }

    // extractKeywords (private — via ReflectionMethod)

    public function test_extract_keywords_parses_parenthesized_or_group_into_array(): void
    {
        $result = $this->callExtractKeywords('(lion OR lions OR lioness*) !horoscop*');

        $this->assertSame(['lion', 'lions', 'lioness'], array_values($result));
    }

    public function test_extract_keywords_strips_trailing_wildcard_from_keywords(): void
    {
        $result = $this->callExtractKeywords('(ukraine* OR kyiv*)');

        $this->assertSame(['ukraine', 'kyiv'], array_values($result));
    }

    public function test_extract_keywords_returns_empty_array_for_input_without_parentheses(): void
    {
        $result = $this->callExtractKeywords('lion lions lioness');

        $this->assertSame([], $result);
    }

    public function test_extract_keywords_returns_empty_array_for_empty_string(): void
    {
        $result = $this->callExtractKeywords('');

        $this->assertSame([], $result);
    }

    public function test_extract_keywords_handles_single_keyword_in_parentheses(): void
    {
        $result = $this->callExtractKeywords('(lion) !horoscope');

        $this->assertSame(['lion'], array_values($result));
    }

    // titleMatchesKeywords (private — via ReflectionMethod)

    public function test_title_matches_keywords_returns_true_for_case_insensitive_match(): void
    {
        $result = $this->callTitleMatchesKeywords('The Lion King Returns', ['lion', 'tigers']);

        $this->assertTrue($result);
    }

    public function test_title_matches_keywords_returns_true_when_keyword_is_uppercase_and_title_is_lowercase(): void
    {
        $result = $this->callTitleMatchesKeywords('lion attacks reported', ['LION']);

        $this->assertTrue($result);
    }

    public function test_title_matches_keywords_returns_false_when_no_keyword_appears_in_title(): void
    {
        $result = $this->callTitleMatchesKeywords('Weather forecast for Tuesday', ['lion', 'tigers', 'leopard']);

        $this->assertFalse($result);
    }

    public function test_title_matches_keywords_returns_false_for_empty_title(): void
    {
        $result = $this->callTitleMatchesKeywords('', ['lion']);

        $this->assertFalse($result);
    }

    public function test_title_matches_keywords_returns_true_on_partial_word_match(): void
    {
        // 'lion' is a substring of 'lions'
        $result = $this->callTitleMatchesKeywords('Three lions on the shirt', ['lion']);

        $this->assertTrue($result);
    }

    // extractExcludeWords (private — via ReflectionMethod)

    public function test_extract_exclude_words_parses_single_word_exclusion(): void
    {
        $result = $this->callExtractExcludeWords('(lion OR lions) !horoscope');

        $this->assertSame(['horoscope'], array_values($result));
    }

    public function test_extract_exclude_words_parses_wildcard_exclusion(): void
    {
        $result = $this->callExtractExcludeWords('(lion OR lions) !horoscop*');

        $this->assertSame(['horoscop*'], array_values($result));
    }

    public function test_extract_exclude_words_parses_quoted_multi_word_exclusion(): void
    {
        $result = $this->callExtractExcludeWords('(lion OR lions) !"sea lion"');

        $this->assertSame(['sea lion'], array_values($result));
    }

    public function test_extract_exclude_words_parses_mixed_exclusions(): void
    {
        $result = $this->callExtractExcludeWords('(lion OR lions) !horoscop* !"sea lion" !football*');

        $this->assertSame(['horoscop*', 'sea lion', 'football*'], array_values($result));
    }

    public function test_extract_exclude_words_returns_empty_for_no_exclusions(): void
    {
        $result = $this->callExtractExcludeWords('(lion OR lions)');

        $this->assertSame([], $result);
    }

    public function test_extract_exclude_words_returns_empty_for_empty_string(): void
    {
        $result = $this->callExtractExcludeWords('');

        $this->assertSame([], $result);
    }

    // titleMatchesExcludeWords (private — via ReflectionMethod)

    public function test_title_matches_exclude_words_rejects_matching_title(): void
    {
        $result = $this->callTitleMatchesExcludeWords('Lions defeat Bears in NFL showdown', ['nfl*']);

        $this->assertTrue($result);
    }

    public function test_title_matches_exclude_words_handles_wildcard_prefix_match(): void
    {
        $result = $this->callTitleMatchesExcludeWords('Your horoscope for today', ['horoscop*']);

        $this->assertTrue($result);
    }

    public function test_title_matches_exclude_words_passes_non_matching_title(): void
    {
        $result = $this->callTitleMatchesExcludeWords('Lion spotted in Kenya wildlife reserve', ['horoscop*', 'nfl*']);

        $this->assertFalse($result);
    }

    public function test_title_matches_exclude_words_is_case_insensitive(): void
    {
        $result = $this->callTitleMatchesExcludeWords('NFL Football Championship', ['football*']);

        $this->assertTrue($result);
    }

    public function test_title_matches_exclude_words_matches_multi_word_exclude(): void
    {
        $result = $this->callTitleMatchesExcludeWords('The Lion King returns to Broadway', ['the lion king']);

        $this->assertTrue($result);
    }

    public function test_title_matches_exclude_words_returns_false_for_empty_exclude_list(): void
    {
        $result = $this->callTitleMatchesExcludeWords('Lion spotted in the wild', []);

        $this->assertFalse($result);
    }

    public function test_title_matches_exclude_words_plain_word_does_not_match_inside_longer_word(): void
    {
        $this->assertFalse($this->callTitleMatchesExcludeWords('На Поліссі вивчатимуть переміщення та поведінку рисі', ['рис', 'рисом', 'рису', 'риса']));
        $this->assertFalse($this->callTitleMatchesExcludeWords('Фотопастка зафіксувала рись', ['рис']));
    }

    public function test_title_matches_exclude_words_plain_word_matches_whole_word(): void
    {
        $this->assertTrue($this->callTitleMatchesExcludeWords('Ціни на рис зросли', ['рис']));
        $this->assertTrue($this->callTitleMatchesExcludeWords('Рис, гречка і пшоно подорожчали', ['рис']));
    }

    public function test_title_matches_exclude_words_wildcard_matches_word_prefix_only(): void
    {
        $this->assertTrue($this->callTitleMatchesExcludeWords('Новий гороскоп на тиждень', ['гороскоп*']));
        $this->assertFalse($this->callTitleMatchesExcludeWords('Microhoroscope study of lions', ['horoscop*']));
    }

    public function test_title_matches_exclude_words_wildcard_inside_quoted_phrase(): void
    {
        $this->assertTrue($this->callTitleMatchesExcludeWords('Jaguars free agency moves', ['free agenc*']));
    }

    // normalizeTitle (public static)

    public function test_normalize_title_converts_to_lowercase(): void
    {
        $this->assertSame('ukraine news', FreeNewsService::normalizeTitle('UKRAINE NEWS'));
    }

    public function test_normalize_title_strips_punctuation(): void
    {
        $this->assertSame('hello world how are you', FreeNewsService::normalizeTitle('Hello, World! How are you?'));
    }

    public function test_normalize_title_collapses_multiple_spaces_to_single_space(): void
    {
        $this->assertSame('lion attacks reported', FreeNewsService::normalizeTitle('lion   attacks   reported'));
    }

    public function test_normalize_title_trims_leading_and_trailing_whitespace(): void
    {
        $this->assertSame('lion news', FreeNewsService::normalizeTitle('  lion news  '));
    }

    public function test_normalize_title_removes_hyphens_and_special_characters(): void
    {
        $this->assertSame('breaking lionattack at zoo 2024', FreeNewsService::normalizeTitle('Breaking: Lion-attack at zoo (2024)'));
    }

    // buildArticleArray (private — via ReflectionMethod)

    public function test_build_article_array_returns_all_14_required_keys(): void
    {
        $metadata = [
            'title' => 'Lion spotted downtown',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'BBC News',
            'clean_url' => 'bbc.com',
            'media' => 'https://example.com/image.jpg',
        ];

        $result = $this->callBuildArticleArray($metadata, 'Full article content here.', 'https://bbc.com/news/lion');

        $expectedKeys = [
            'title', 'link', 'published_date', 'author', 'content',
            'summary', 'id', '_id', 'language', 'name_source',
            'rights', 'clean_url', 'domain_url', 'media',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $result, "Article array is missing key: {$key}");
        }

        $this->assertCount(14, $result);
    }

    public function test_build_article_array_maps_fields_correctly(): void
    {
        $metadata = [
            'title' => 'Lion spotted downtown',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'BBC News',
            'clean_url' => 'bbc.com',
            'media' => null,
        ];

        $result = $this->callBuildArticleArray(
            $metadata,
            'Full article content here.',
            'https://bbc.com/news/lion',
            'John Doe',
            'https://example.com/img.jpg'
        );

        $this->assertSame('Lion spotted downtown', $result['title']);
        $this->assertSame('https://bbc.com/news/lion', $result['link']);
        $this->assertSame('2024-01-15 10:00:00', $result['published_date']);
        $this->assertSame('John Doe', $result['author']);
        $this->assertSame('Full article content here.', $result['content']);
        $this->assertSame('en', $result['language']);
        $this->assertSame('BBC News', $result['name_source']);
        $this->assertNull($result['rights']);
        $this->assertSame('bbc.com', $result['clean_url']);
        $this->assertSame('bbc.com', $result['domain_url']);
        $this->assertSame('https://example.com/img.jpg', $result['media']);
    }

    public function test_build_article_array_id_and_underscore_id_are_equal(): void
    {
        $metadata = [
            'title' => 'Test title',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'Source',
            'clean_url' => 'example.com',
            'media' => null,
        ];

        $result = $this->callBuildArticleArray($metadata, 'content', 'https://example.com/test');

        $this->assertSame($result['id'], $result['_id']);
        $this->assertSame(32, strlen($result['id']));
    }

    public function test_build_article_array_uses_metadata_media_when_image_param_is_null(): void
    {
        $metadata = [
            'title' => 'Test title',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'Source',
            'clean_url' => 'example.com',
            'media' => 'https://example.com/og-image.jpg',
        ];

        $result = $this->callBuildArticleArray($metadata, 'content', 'https://example.com/test', null, null);

        $this->assertSame('https://example.com/og-image.jpg', $result['media']);
    }

    public function test_build_article_array_summary_is_truncated_to_500_chars(): void
    {
        $longContent = str_repeat('a', 600);
        $metadata = [
            'title' => 'Test title',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'Source',
            'clean_url' => 'example.com',
            'media' => null,
        ];

        $result = $this->callBuildArticleArray($metadata, $longContent, 'https://example.com/test');

        $this->assertLessThanOrEqual(503, mb_strlen($result['summary'])); // 500 + '...'
        $this->assertLessThan(mb_strlen($longContent), mb_strlen($result['summary']));
    }

    // isUrlSafe (private — via ReflectionMethod)

    public function test_is_url_safe_rejects_non_http_scheme(): void
    {
        $this->assertFalse($this->callIsUrlSafe('ftp://example.com'));
        $this->assertFalse($this->callIsUrlSafe('file:///etc/passwd'));
        $this->assertFalse($this->callIsUrlSafe('javascript:alert(1)'));
    }

    public function test_is_url_safe_rejects_private_ipv4(): void
    {
        $this->assertFalse($this->callIsUrlSafe('http://127.0.0.1/test'));
        $this->assertFalse($this->callIsUrlSafe('http://192.168.1.1/test'));
        $this->assertFalse($this->callIsUrlSafe('http://10.0.0.1/test'));
    }

    public function test_is_url_safe_accepts_valid_public_url(): void
    {
        $this->assertTrue($this->callIsUrlSafe('https://example.com/article'));
    }

    public function test_is_url_safe_rejects_empty_host(): void
    {
        $this->assertFalse($this->callIsUrlSafe('http:///path'));
    }

    public function test_is_url_safe_blocks_private_ipv6_via_aaaa_records(): void
    {
        // Direct IPv6 loopback as host — gethostbyname won't resolve it,
        // but the method should still reject it (fail closed on DNS failure for non-IP hosts,
        // or blocked by filter_var for IP literals)
        $this->assertFalse($this->callIsUrlSafe('http://[::1]/test'));
    }

    // getNews — merges both sources

    public function test_get_news_calls_both_sources(): void
    {
        config(['services.news.max_enrich' => 0]);

        $googleArticle = $this->makeArticle('Lion attacks in Africa', 'https://example.com/google', '2024-01-15 10:00:00');
        $gdeltArticle = $this->makeArticle('Lion sighted near town', 'https://example.com/gdelt', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('built-google-query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$googleArticle]);

        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('built-gdelt-query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([$gdeltArticle]);

        $this->service->getNews('(lion OR lions)');

        // Mockery's shouldReceive()->once() expectations above serve as the assertions
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_get_news_google_only_skips_gdelt(): void
    {
        config(['services.news.max_enrich' => 0]);

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('built-google-query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([]);
        $this->gdeltSource->shouldNotReceive('buildQuery');
        $this->gdeltSource->shouldNotReceive('fetch');

        $this->service->getNews('(левеня OR левенята)', 'uk', true);

        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_get_news_returns_articles_from_both_sources_merged(): void
    {
        config(['services.news.max_enrich' => 2]);

        $googleArticle = $this->makeArticle('Lion attacks in Africa', 'https://example.com/google', '2024-01-15 10:00:00');
        $gdeltArticle = $this->makeArticle('Lion sighted near town', 'https://example.com/gdelt', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('built-google-query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$googleArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('built-gdelt-query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([$gdeltArticle]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
        $titles = array_column($result, 'title');
        $this->assertContains('Lion attacks in Africa', $titles);
        $this->assertContains('Lion sighted near town', $titles);
    }

    public function test_get_news_filters_articles_whose_title_does_not_match_any_keyword(): void
    {
        $matchingArticle = $this->makeArticle('Lion attacks villager', 'https://example.com/1', '2024-01-15 10:00:00');
        $nonMatchingArticle = $this->makeArticle('Weather forecast for Tuesday', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$matchingArticle, $nonMatchingArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion attacks villager', $result[0]['title']);
    }

    public function test_get_news_deduplicates_articles_with_highly_similar_titles(): void
    {
        // These two titles are nearly identical — above 70% similarity threshold
        $article1 = $this->makeArticle('Lion attacks villager in Kenya today', 'https://example.com/1', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion attacks villager in Kenya today', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([$article2]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
    }

    public function test_get_news_deduplicates_cross_source_when_google_has_source_suffix(): void
    {
        // Google returns title WITH source suffix, GDELT returns the same title WITHOUT suffix
        $googleArticle = [
            'title' => 'Lion spotted in Kenya - Reuters',
            'link' => 'https://reuters.com/world/lion-kenya',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'Reuters',
            'clean_url' => 'reuters.com',
            'media' => null,
        ];
        $gdeltArticle = [
            'title' => 'Lion spotted in Kenya',
            'link' => 'https://reuters.com/world/lion-kenya-2',
            'published_date' => '2024-01-15 10:30:00',
            'language' => 'en',
            'name_source' => 'reuters.com',
            'clean_url' => 'reuters.com',
            'media' => null,
        ];

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$googleArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([$gdeltArticle]);

        $result = $this->service->getNews('(lion OR lions)');

        // Both refer to the same article — only one should survive dedup
        $this->assertCount(1, $result);
    }

    public function test_get_news_title_dedup_filter_receives_stripped_titles(): void
    {
        // Google article with source suffix — the filter should receive the STRIPPED title
        $googleArticle = [
            'title' => 'Lion rescued from poachers - BBC News',
            'link' => 'https://bbc.com/news/lion-rescued',
            'published_date' => '2024-01-15 10:00:00',
            'language' => 'en',
            'name_source' => 'BBC News',
            'clean_url' => 'bbc.com',
            'media' => null,
        ];

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$googleArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $receivedArticles = null;
        $this->service->setTitleDedupFilter(function (array $articles) use (&$receivedArticles): array {
            $receivedArticles = $articles;
            return $articles;
        });

        $this->service->getNews('(lion OR lions)');

        $this->assertNotNull($receivedArticles);
        $this->assertCount(1, $receivedArticles);
        // Title must be stripped BEFORE reaching the DB dedup filter
        $this->assertSame('Lion rescued from poachers', $receivedArticles[0]['title']);
    }

    public function test_get_news_keeps_articles_with_sufficiently_different_titles(): void
    {
        $article1 = $this->makeArticle('Lion attacks villager in Kenya', 'https://example.com/1', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion population grows across Africa', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([$article2]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
    }

    public function test_get_news_returns_empty_array_when_both_sources_fail(): void
    {
        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andThrow(new \RuntimeException('network error'));
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andThrow(new \RuntimeException('network error'));

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertSame([], $result);
    }

    public function test_get_news_sorts_results_oldest_first(): void
    {
        $older = $this->makeArticle('Lion pride spotted near Nairobi wildlife reserve', 'https://example.com/older', '2024-01-15 08:00:00');
        $newer = $this->makeArticle('Authorities issue warning after lion escapes zoo enclosure', 'https://example.com/newer', '2024-01-15 12:00:00');

        // Return newer first to confirm sorting reverses the order
        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$newer, $older]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
        $this->assertSame('2024-01-15 08:00:00', $result[0]['published_date']);
        $this->assertSame('2024-01-15 12:00:00', $result[1]['published_date']);
    }

    public function test_get_news_filters_articles_from_excluded_domains(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $excludedArticle = $this->makeArticle('Lion in sport news', 'https://sport.ua/news/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $excludedArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_filters_articles_from_keyword_blocked_prefix_ubuy(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $ubuyArticle = $this->makeArticle('Lion figurine for sale', 'https://ubuy.gy/product/1', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $ubuyArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_filters_articles_from_keyword_blocked_prefix_espn(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $espnArticle = $this->makeArticle('Lions vs Bears game recap', 'https://espn.co.uk/nfl/story', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $espnArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_keyword_prefix_blocks_subdomains_too(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $subdomainArticle = $this->makeArticle('Lion toy on sale', 'https://shop.ubuy.bf/item/1', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $subdomainArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_keyword_prefix_does_not_block_unrelated_domain(): void
    {
        $article1 = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion conservation efforts', 'https://espncdn.com/article/1', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1, $article2]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
    }

    public function test_get_news_filters_articles_with_blocked_url_path_fckeditor(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $junkArticle = $this->makeArticle('Some page', 'https://bau.edu.jo/fckeditor/editor/filemanager/browser/default/browser.html', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $junkArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_filters_articles_with_url_encoded_blocked_path(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $junkArticle = $this->makeArticle('Some page', 'https://bau.edu.jo/%66ckeditor/editor/filemanager/browser/default/browser.html', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $junkArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_filters_articles_with_mixed_case_blocked_path(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $junkArticle = $this->makeArticle('Some page', 'https://bau.edu.jo/FCKeditor/editor/filemanager/browser/default/browser.html', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $junkArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_filters_articles_with_blocked_url_path_pannellum(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $junkArticle = $this->makeArticle('3D viewer', 'https://silkroad3d.com/wp-content/pannellum/pannellum.htm?config=foo', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $junkArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_url_path_filter_allows_legitimate_urls_through(): void
    {
        $article1 = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/lion-spotted', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion conservation efforts', 'https://wwf.org/species/lion-conservation', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1, $article2]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
    }

    public function test_get_news_url_path_filter_works_regardless_of_domain(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $junkArticle = $this->makeArticle('University page', 'https://legitimate-university.edu/fckeditor/editor/filemanager/browser.html', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $junkArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_url_path_filter_allows_all_when_patterns_empty(): void
    {
        $article1 = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion page with junk path', 'https://example.com/fckeditor/editor/filemanager/browser.html', '2024-01-15 11:00:00');

        // Clear blocked URL patterns to simulate missing/empty JSON file
        $ref = new \ReflectionProperty($this->service, 'blockedUrlPatterns');
        $ref->setValue($this->service, []);

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1, $article2]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
    }

    public function test_get_news_url_path_filter_ignores_query_string_matches(): void
    {
        $article1 = $this->makeArticle('Lion spotted in Kenya', 'https://bbc.com/news/1', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion article with query param', 'https://example.com/news/article?ref=fckeditor/editor/filemanager', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1, $article2]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
    }

    public function test_get_news_exclude_words_filter_rejects_title_with_exclude_term(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/1', '2024-01-15 10:00:00');
        $badArticle = $this->makeArticle('Lions horoscope reading for March', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $badArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions) !horoscop*');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted in Kenya', $result[0]['title']);
    }

    public function test_get_news_exclude_words_filter_with_wildcard_rejects_matching_title(): void
    {
        $goodArticle = $this->makeArticle('Tiger seen in national park', 'https://example.com/1', '2024-01-15 10:00:00');
        $badArticle = $this->makeArticle('Tiger football championship game', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $badArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(tiger OR tigers) !football*');

        $this->assertCount(1, $result);
        $this->assertSame('Tiger seen in national park', $result[0]['title']);
    }

    public function test_get_news_skips_articles_with_empty_title(): void
    {
        $articleWithTitle = $this->makeArticle('Lion spotted', 'https://example.com/1', '2024-01-15 10:00:00');
        $articleNoTitle = $this->makeArticle('', 'https://example.com/2', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$articleWithTitle, $articleNoTitle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertSame('Lion spotted', $result[0]['title']);
    }

    // setTitleDedupFilter — pre-extraction DB dedup

    public function test_get_news_with_title_dedup_filter_skips_extraction_for_filtered_articles(): void
    {
        // Titles must be distinct enough to pass the 70% batch dedup
        $articles = [
            $this->makeArticle('Lion pride spotted near Nairobi reserve', 'https://example.com/1', '2024-01-15 10:00:00'),
            $this->makeArticle('Lion cub rescued from poachers in Tanzania', 'https://example.com/2', '2024-01-15 11:00:00'),
            $this->makeArticle('Mountain lion attacks livestock in Colorado ranch', 'https://example.com/3', '2024-01-15 12:00:00'),
            $this->makeArticle('Lion conservation program launches in South Africa', 'https://example.com/4', '2024-01-15 13:00:00'),
            $this->makeArticle('Asiatic lion population grows in Gujarat sanctuary', 'https://example.com/5', '2024-01-15 14:00:00'),
        ];

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn($articles);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Filter removes articles 2 and 4 (simulating DB duplicates)
        $this->service->setTitleDedupFilter(function (array $articles): array {
            return array_values(array_filter($articles, function (array $a) {
                return !str_contains($a['title'], 'rescued from poachers') && !str_contains($a['title'], 'conservation program');
            }));
        });

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(3, $result);
        $titles = array_column($result, 'title');
        $this->assertContains('Lion pride spotted near Nairobi reserve', $titles);
        $this->assertNotContains('Lion cub rescued from poachers in Tanzania', $titles);
        $this->assertContains('Mountain lion attacks livestock in Colorado ranch', $titles);
        $this->assertNotContains('Lion conservation program launches in South Africa', $titles);
        $this->assertContains('Asiatic lion population grows in Gujarat sanctuary', $titles);
    }

    public function test_get_news_without_title_dedup_filter_passes_all_articles_to_extraction(): void
    {
        // Titles must be distinct enough to pass the 70% batch dedup
        $articles = [
            $this->makeArticle('Lion pride spotted near Nairobi reserve', 'https://example.com/1', '2024-01-15 10:00:00'),
            $this->makeArticle('Mountain lion attacks livestock in Colorado ranch', 'https://example.com/2', '2024-01-15 11:00:00'),
            $this->makeArticle('Asiatic lion population grows in Gujarat sanctuary', 'https://example.com/3', '2024-01-15 12:00:00'),
        ];

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn($articles);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // No filter set — all should proceed

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(3, $result);
    }

    public function test_get_news_title_dedup_filter_receives_only_phase2_survivors(): void
    {
        $matchingArticle = $this->makeArticle('Lion spotted in Africa', 'https://example.com/1', '2024-01-15 10:00:00');
        $nonMatchingArticle = $this->makeArticle('Weather forecast for Tuesday', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$matchingArticle, $nonMatchingArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Spy callable to capture what the filter receives
        $receivedArticles = null;
        $this->service->setTitleDedupFilter(function (array $articles) use (&$receivedArticles): array {
            $receivedArticles = $articles;
            return $articles; // pass-through
        });

        $this->service->getNews('(lion OR lions)');

        // Filter should only receive the matching article (non-matching was removed in Phase 2)
        $this->assertNotNull($receivedArticles);
        $this->assertCount(1, $receivedArticles);
        $this->assertSame('Lion spotted in Africa', $receivedArticles[0]['title']);
    }

    // setUrlSeenCache — URL-based cross-run dedup

    public function test_get_news_skips_article_when_url_seen_checker_returns_true(): void
    {
        $article = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/seen', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $markerCalled = false;
        $this->service->setUrlSeenCache(
            fn(string $url) => true, // all URLs are "seen"
            function (string $url) use (&$markerCalled) { $markerCalled = true; },
        );

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(0, $result);
        $this->assertFalse($markerCalled, 'Marker should not be called for cached (skipped) articles');
    }

    public function test_get_news_proceeds_normally_when_url_seen_checker_returns_false(): void
    {
        $article1 = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/1', '2024-01-15 10:00:00');
        $article2 = $this->makeArticle('Lion population grows across Africa', 'https://example.com/2', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article1, $article2]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->service->setUrlSeenCache(
            fn(string $url) => false, // nothing is "seen"
            fn(string $url) => null,
        );

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(2, $result);
    }

    public function test_get_news_marks_title_excluded_articles_as_seen(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/good', '2024-01-15 10:00:00');
        $excludedArticle = $this->makeArticle('Lions horoscope reading for March', 'https://example.com/excluded', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $excludedArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $markedUrls = [];
        $this->service->setUrlSeenCache(
            fn(string $url) => false,
            function (string $url) use (&$markedUrls) { $markedUrls[] = $url; },
        );

        $this->service->getNews('(lion OR lions) !horoscop*');

        $this->assertContains('https://example.com/excluded', $markedUrls);
    }

    public function test_get_news_marks_keyword_irrelevant_articles_as_seen(): void
    {
        $matchingArticle = $this->makeArticle('Lion attacks villager', 'https://example.com/match', '2024-01-15 10:00:00');
        $irrelevantArticle = $this->makeArticle('Weather forecast for Tuesday', 'https://example.com/irrelevant', '2024-01-15 11:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$matchingArticle, $irrelevantArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $markedUrls = [];
        $this->service->setUrlSeenCache(
            fn(string $url) => false,
            function (string $url) use (&$markedUrls) { $markedUrls[] = $url; },
        );

        $this->service->getNews('(lion OR lions)');

        $this->assertContains('https://example.com/irrelevant', $markedUrls);
    }

    public function test_get_news_does_not_mark_failed_extraction_as_seen(): void
    {
        $article = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/fail', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $markedUrls = [];
        $this->service->setUrlSeenCache(
            fn(string $url) => false,
            function (string $url) use (&$markedUrls) { $markedUrls[] = $url; },
        );

        $this->overrideHttpFake(['*' => Http::response('', 404)]);

        $this->service->getNews('(lion OR lions)');

        // The marker should NOT be called for articles with failed extraction
        // (content == title fallback means extraction failed)
        $this->assertNotContains('https://example.com/fail', $markedUrls);
    }

    public function test_get_news_marks_successfully_extracted_article_as_seen(): void
    {
        $article = $this->makeArticle(
            'Lion spotted in Kenya',
            'https://example.com/success',
            '2024-01-15 10:00:00'
        );

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $markedUrls = [];
        $this->service->setUrlSeenCache(
            fn(string $url) => false,
            function (string $url) use (&$markedUrls) { $markedUrls[] = $url; },
        );

        // setUp provides valid HTML for all URLs — extraction succeeds

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertContains('https://example.com/success', $markedUrls);
    }

    public function test_get_news_does_not_check_url_cache_for_empty_link(): void
    {
        $article = $this->makeArticle('Lion spotted in Kenya', '', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $checkerCalled = false;
        $this->service->setUrlSeenCache(
            function (string $url) use (&$checkerCalled) { $checkerCalled = true; return true; },
            fn(string $url) => null,
        );

        $this->service->getNews('(lion OR lions)');

        $this->assertFalse($checkerCalled, 'URL cache checker should not be called for articles with empty links');
    }

    public function test_get_news_marks_domain_filtered_articles_as_seen(): void
    {
        $goodArticle = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/good', '2024-01-15 10:00:00');
        $domainArticle = [
            'title' => 'Lion news from blocked domain',
            'link' => 'https://champion.com.ua/blocked',
            'published_date' => '2024-01-15 11:00:00',
            'language' => 'en',
            'name_source' => 'Test Source',
            'clean_url' => 'champion.com.ua',
            'media' => null,
        ];

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$goodArticle, $domainArticle]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $markedUrls = [];
        $this->service->setUrlSeenCache(
            fn(string $url) => false,
            function (string $url) use (&$markedUrls) { $markedUrls[] = $url; },
        );

        $this->service->getNews('(lion OR lions)');

        $this->assertContains('https://champion.com.ua/blocked', $markedUrls);
    }

    // Metrics

    public function test_get_last_decode_total_and_success_default_to_zero(): void
    {
        $this->assertSame(0, $this->service->getLastDecodeTotal());
        $this->assertSame(0, $this->service->getLastDecodeSuccess());
    }

    public function test_decode_rate_counts_successful_url_resolution(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn('https://example.com/real-article');

        $this->seedDnsCache(['news.google.com' => true, 'example.com' => true]);
        $this->service->getNews('(lion OR lions)');

        $this->assertSame(1, $this->service->getLastDecodeTotal());
        $this->assertSame(1, $this->service->getLastDecodeSuccess());
    }

    public function test_decode_rate_counts_success_even_when_content_fetch_fails(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn('https://example.com/real-article');

        $this->seedDnsCache(['news.google.com' => true, 'example.com' => true]);
        $this->overrideHttpFake(['*' => Http::response('', 404)]);

        $this->service->getNews('(lion OR lions)');

        // Decode succeeded (URL resolved to valid https), even though content fetch failed
        $this->assertSame(1, $this->service->getLastDecodeTotal());
        $this->assertSame(1, $this->service->getLastDecodeSuccess());
    }

    public function test_decode_rate_counts_success_even_when_decoded_url_is_unsafe(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Decode to a private IP (unsafe) — decode still succeeded
        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn('https://192.168.1.1/internal-article');

        $this->seedDnsCache(['news.google.com' => true, '192.168.1.1' => false]);
        $this->service->getNews('(lion OR lions)');

        $this->assertSame(1, $this->service->getLastDecodeTotal());
        $this->assertSame(1, $this->service->getLastDecodeSuccess());
    }

    public function test_decode_rate_counts_failure_when_decoder_returns_null(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn(null);

        $this->seedDnsCache(['news.google.com' => true]);
        $this->service->getNews('(lion OR lions)');

        $this->assertSame(1, $this->service->getLastDecodeTotal());
        $this->assertSame(0, $this->service->getLastDecodeSuccess());
    }

    public function test_decode_rate_does_not_count_non_google_urls(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://bbc.com/lion-article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->seedDnsCache(['bbc.com' => true]);
        $this->service->getNews('(lion OR lions)');

        $this->assertSame(0, $this->service->getLastDecodeTotal());
        $this->assertSame(0, $this->service->getLastDecodeSuccess());
    }

    public function test_decode_rate_counts_failure_for_non_http_decoded_url(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn('ftp://files.example.com/article');

        $this->seedDnsCache(['news.google.com' => true]);
        $this->service->getNews('(lion OR lions)');

        // ftp:// is not http/https — counts as decode failure
        $this->assertSame(1, $this->service->getLastDecodeTotal());
        $this->assertSame(0, $this->service->getLastDecodeSuccess());
    }

    public function test_post_decode_domain_exclusion_blocks_google_redirect_to_blocked_domain(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Decode resolves to a blocked domain (walmart.com is in blocked_domains.json)
        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn('https://walmart.com/some-product');

        $this->seedDnsCache(['news.google.com' => true, 'walmart.com' => true]);
        $result = $this->service->getNews('(lion OR lions)');

        // Article should be skipped (title-only fallback → filtered out)
        $this->assertCount(0, $result);
        // No HTTP calls to walmart.com
        Http::assertNotSent(fn($req) => str_contains($req->url(), 'walmart.com'));
    }

    public function test_post_decode_path_exclusion_blocks_google_redirect_to_blocked_path(): void
    {
        $article = $this->makeArticle('Lion spotted', 'https://news.google.com/articles/abc', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Decode resolves to URL with blocked path pattern (fckeditor)
        $this->urlDecoder->shouldReceive('decode')
            ->with('https://news.google.com/articles/abc')
            ->once()
            ->andReturn('https://cfn.org.br/wp-content/uploads/forum/fckeditor/editor/filemanager/browser.html');

        $this->seedDnsCache(['news.google.com' => true, 'cfn.org.br' => true]);
        $result = $this->service->getNews('(lion OR lions)');

        // Article should be skipped
        $this->assertCount(0, $result);
        // No HTTP calls to cfn.org.br
        Http::assertNotSent(fn($req) => str_contains($req->url(), 'cfn.org.br'));
    }

    public function test_was_gdelt_rate_limited_defaults_to_false(): void
    {
        $this->assertFalse($this->service->wasGdeltRateLimited());
    }

    public function test_was_gdelt_rate_limited_propagates_from_gdelt_source(): void
    {
        config(['services.news.max_enrich' => 0]);

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);
        $this->gdeltSource->shouldReceive('wasRateLimited')->once()->andReturn(true);

        $this->service->getNews('(lion OR lions)');

        $this->assertTrue($this->service->wasGdeltRateLimited());
    }

    public function test_get_news_resets_metrics_on_each_call(): void
    {
        config(['services.news.max_enrich' => 0]);

        // First call: GDELT rate limited
        $this->googleSource->shouldReceive('buildQuery')->twice()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->twice()->andReturn([]);
        $this->gdeltSource->shouldReceive('buildQuery')->twice()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->twice()->andReturn([]);
        $this->gdeltSource->shouldReceive('wasRateLimited')->twice()->andReturn(true, false);

        $this->service->getNews('(lion OR lions)');
        $this->assertTrue($this->service->wasGdeltRateLimited());

        // Second call: no rate limit — metrics should reflect only this call
        $this->service->getNews('(lion OR lions)');
        $this->assertSame(0, $this->service->getLastDecodeTotal());
        $this->assertSame(0, $this->service->getLastDecodeSuccess());
        $this->assertFalse($this->service->wasGdeltRateLimited());
    }

    public function test_get_news_skips_articles_with_title_only_content(): void
    {
        $article = $this->makeArticle('Lion spotted in Kenya', 'https://example.com/fail', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->overrideHttpFake(['*' => Http::response('', 404)]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(0, $result);
    }

    // Helpers

    private function callExtractKeywords(string $query): array
    {
        $method = new ReflectionMethod(FreeNewsService::class, 'extractKeywords');
        return $method->invoke($this->service, $query);
    }

    private function callTitleMatchesKeywords(string $title, array $keywords): bool
    {
        $method = new ReflectionMethod(FreeNewsService::class, 'titleMatchesKeywords');
        return $method->invoke($this->service, $title, $keywords);
    }

    private function callExtractExcludeWords(string $query): array
    {
        $method = new ReflectionMethod(FreeNewsService::class, 'extractExcludeWords');
        return $method->invoke($this->service, $query);
    }

    private function callTitleMatchesExcludeWords(string $title, array $excludeWords): bool
    {
        $method = new ReflectionMethod(FreeNewsService::class, 'titleMatchesExcludeWords');
        return $method->invoke($this->service, $title, $excludeWords);
    }

    private function callBuildArticleArray(array $metadata, string $content, string $link, ?string $author = null, ?string $image = null): array
    {
        $method = new ReflectionMethod(FreeNewsService::class, 'buildArticleArray');
        return $method->invoke($this->service, $metadata, $content, $link, $author, $image);
    }

    // --- Fallback chain tests ---

    public function test_extract_content_raw_http_success_uses_readability(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Default Http::fake returns readableHtml for all URLs (step 1 succeeds)
        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertStringContainsString('substantial test article body', $result[0]['content']);
        Http::assertSentCount(1); // Only raw HTTP, no Jina/Scrape.do/ScraperAPI
    }

    public function test_extract_content_raw_fail_jina_success_skips_readability(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $jinaBody = "Title: Lion found\nURL Source: https://example.com/article\n\n"
            . "![Image 1: A lion](https://example.com/lion.jpg)\n\n"
            . str_repeat('A lion was found in the wild savanna of Kenya by researchers. ', 10);

        $this->overrideHttpFake([
            'https://r.jina.ai/*' => Http::response($jinaBody, 200),
            'https://example.com/*' => Http::response('', 500),
        ]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertStringContainsString('lion was found in the wild savanna', $result[0]['content']);
        $this->assertSame('https://example.com/lion.jpg', $result[0]['media']);
        // Should not contain HTML tags or markdown syntax (Readability was skipped)
        $this->assertStringNotContainsString('<', $result[0]['content']);
        $this->assertStringNotContainsString('](', $result[0]['content']);
    }

    public function test_extract_content_raw_and_jina_fail_diffbot_success(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        config(['scraper.diffbot_token' => 'test-token']);

        $diffbotBody = str_repeat('A lion was found in the wild savanna by researchers near Nairobi. ', 10);

        $this->overrideHttpFake([
            'https://r.jina.ai/*' => Http::response('', 500),
            'https://api.diffbot.com/*' => Http::response([
                'objects' => [['text' => $diffbotBody, 'author' => 'Test Author', 'images' => [['url' => 'https://example.com/lion.jpg']]]],
            ], 200),
            'https://example.com/*' => Http::response('', 500),
        ]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertStringContainsString('lion was found in the wild savanna', $result[0]['content']);
    }

    public function test_extract_content_all_fail_returns_title_only(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $this->overrideHttpFake([
            '*' => Http::response('', 500),
        ]);

        $result = $this->service->getNews('(lion OR lions)');

        // Article skipped because content == title (extraction failed)
        $this->assertCount(0, $result);
    }

    public function test_extract_content_jina_under_200_chars_falls_through(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        config(['scraper.diffbot_token' => 'test-token']);

        $diffbotBody = str_repeat('A lion was found in the wild savanna by researchers near Nairobi. ', 10);

        $this->overrideHttpFake([
            'https://r.jina.ai/*' => Http::response("Title: Short\n\nToo short.", 200),
            'https://api.diffbot.com/*' => Http::response([
                'objects' => [['text' => $diffbotBody, 'author' => 'Test Author']],
            ], 200),
            'https://example.com/*' => Http::response('', 500),
        ]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        // Should have used Diffbot, not Jina's short content
        $this->assertStringContainsString('lion was found in the wild savanna', $result[0]['content']);
    }

    public function test_extract_content_scraperapi_success_uses_readability(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        config(['scraper.diffbot_token' => '', 'scraper.key' => 'test-scraper-key', 'scraper.url' => 'https://api.scraperapi.com']);

        $this->overrideHttpFake([
            'https://r.jina.ai/*' => Http::response('', 500),
            'https://api.scraperapi.com*' => Http::response($this->readableHtml(), 200),
            'https://example.com/*' => Http::response('', 500),
        ]);

        $result = $this->service->getNews('(lion OR lions)');

        $this->assertCount(1, $result);
        $this->assertStringContainsString('substantial test article body', $result[0]['content']);
    }

    public function test_extract_content_empty_api_key_skips_step(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        // Ensure Diffbot and ScraperAPI keys are empty (should be skipped)
        config(['scraper.diffbot_token' => '', 'scraper.key' => '']);

        $this->overrideHttpFake([
            'https://r.jina.ai/*' => Http::response('', 500),
            'https://example.com/*' => Http::response('', 500),
        ]);

        $result = $this->service->getNews('(lion OR lions)');

        // All steps failed or skipped → no articles
        $this->assertCount(0, $result);
        // Diffbot and ScraperAPI should NOT have been called
        Http::assertNotSent(fn($req) => str_contains($req->url(), 'api.diffbot.com'));
        Http::assertNotSent(fn($req) => str_contains($req->url(), 'scraperapi.com'));
    }

    public function test_parse_jina_response_extracts_content_and_image(): void
    {
        $response = "Title: Test Article\nURL Source: https://example.com\nPublished Time: 2024-01-15\n\n"
            . "![Image 1: A photo](https://example.com/photo.jpg)\n\n"
            . str_repeat('This is the article body with substantial content for extraction. ', 10);

        $method = new ReflectionMethod(FreeNewsService::class, 'parseJinaResponse');
        $result = $method->invoke($this->service, $response);

        $this->assertNotNull($result['content']);
        $this->assertStringContainsString('article body with substantial content', $result['content']);
        $this->assertSame('https://example.com/photo.jpg', $result['image']);
        $this->assertStringNotContainsString('Title:', $result['content']);
        $this->assertStringNotContainsString('URL Source:', $result['content']);
        // Markdown link/image syntax must be stripped
        $this->assertStringNotContainsString('](', $result['content']);
    }

    public function test_parse_jina_response_without_headers_returns_content(): void
    {
        $response = str_repeat('This is plain article content without any Jina metadata headers present. ', 10);

        $method = new ReflectionMethod(FreeNewsService::class, 'parseJinaResponse');
        $result = $method->invoke($this->service, $response);

        $this->assertNotNull($result['content']);
        $this->assertStringContainsString('plain article content', $result['content']);
    }

    public function test_parse_jina_response_returns_null_for_short_content(): void
    {
        $response = "Title: Short\nURL Source: https://example.com\n\nToo short.";

        $method = new ReflectionMethod(FreeNewsService::class, 'parseJinaResponse');
        $result = $method->invoke($this->service, $response);

        $this->assertNull($result['content']);
        $this->assertNull($result['image']);
    }

    public function test_jina_success_triggers_sleep(): void
    {
        $article = $this->makeArticle('Lion found', 'https://example.com/article', '2024-01-15 10:00:00');

        $this->googleSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->googleSource->shouldReceive('fetch')->once()->andReturn([$article]);
        $this->gdeltSource->shouldReceive('buildQuery')->once()->andReturn('query');
        $this->gdeltSource->shouldReceive('fetch')->once()->andReturn([]);

        $jinaBody = "Title: Lion found\n\n"
            . str_repeat('A lion was found in the wild savanna of Kenya by researchers. ', 10);

        $this->overrideHttpFake([
            'https://r.jina.ai/*' => Http::response($jinaBody, 200),
            'https://example.com/*' => Http::response('', 500),
        ]);

        $this->service->getNews('(lion OR lions)');

        Sleep::assertSleptTimes(3); // 2s between sources + 2s Jina delay + 1s polite crawl delay
    }

    private function callIsUrlSafe(string $url): bool
    {
        $method = new ReflectionMethod(FreeNewsService::class, 'isUrlSafe');
        return $method->invoke($this->service, $url);
    }

    private function seedDnsCache(array $entries): void
    {
        $prop = new ReflectionProperty(FreeNewsService::class, 'dnsCache');
        $prop->setValue($this->service, $entries);
    }

    private function overrideHttpFake(array $stubs): void
    {
        $factory = Http::getFacadeRoot();
        $prop = new ReflectionProperty($factory, 'stubCallbacks');
        $prop->setValue($factory, collect());
        Http::fake($stubs);
    }

    private function readableHtml(): string
    {
        return '<html><head><title>Article</title></head><body><article><p>'
            . str_repeat('This is a substantial test article body with enough content for readability extraction purposes. ', 10)
            . '</p></article></body></html>';
    }

    private function makeArticle(string $title, string $link, string $publishedDate, string $lang = 'en'): array
    {
        return [
            'title' => $title,
            'link' => $link,
            'published_date' => $publishedDate,
            'language' => $lang,
            'name_source' => 'Test Source',
            'clean_url' => parse_url($link, PHP_URL_HOST) ?? 'example.com',
            'media' => null,
        ];
    }
}
