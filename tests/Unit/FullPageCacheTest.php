<?php

namespace Unit;

use Servebolt\Optimizer\Admin\FullPageCacheControl\Ajax\HtmlCachePostExclusion;
use Servebolt\Optimizer\FullPageCache\CachePostExclusion;
use Servebolt\Optimizer\FullPageCache\FullPageCache;
use Servebolt\Optimizer\FullPageCache\FullPageCacheHeaders;
use Servebolt\Optimizer\FullPageCache\FullPageCacheSettings;
use Servebolt\Optimizer\Queue\Queues\WpObjectQueue;
use Servebolt\Optimizer\Utils\DatabaseMigration\MigrationRunner;
use ServeboltWPUnitTestCase;
use Unit\Traits\CachePurgeTestTrait;
use Unit\Traits\HeaderTestTrait;

/**
 * Class FullPageCacheTest
 */
class FullPageCacheTest extends ServeboltWPUnitTestCase
{
    use CachePurgeTestTrait, HeaderTestTrait;

    public function setUp() : void
    {
        parent::setUp();
        MigrationRunner::run(); // We need the custom tables for the queue system to work
    }

    public function tearDown() : void
    {
        parent::tearDown();
        MigrationRunner::cleanup();
    }

    public function testThatPostGetsExcludedFromCache()
    {
        $postId = 1;
        $this->assertFalse(CachePostExclusion::shouldExcludePostFromCache($postId));
        $this->assertTrue(CachePostExclusion::excludePostFromCache($postId));
        $this->assertTrue(CachePostExclusion::shouldExcludePostFromCache($postId));
        $this->assertFalse(CachePostExclusion::shouldExcludePostFromCache(2));
        $this->assertEquals([$postId], CachePostExclusion::getIdsToExcludeFromCache());
        $this->assertTrue(CachePostExclusion::clearExcludePostFromCache());
        $this->assertEquals([], CachePostExclusion::getIdsToExcludeFromCache());
        $this->assertFalse(CachePostExclusion::shouldExcludePostFromCache($postId));
        $this->assertTrue(CachePostExclusion::excludePostsFromCache([$postId]));
        $this->assertTrue(CachePostExclusion::shouldExcludePostFromCache($postId));
        $this->assertTrue(CachePostExclusion::setIdsToExcludeFromCache([1, 2]));
        $this->assertEquals([1, 2], CachePostExclusion::getIdsToExcludeFromCache());
    }

    public function testThatCacheHeadersGetSetWhenPostIsExcludedFromCache()
    {
        FullPageCacheSettings::htmlCacheToggleActive(true);
        $instance = $this->setupHeaderTest();

        $postId = $this->factory()->post->create();
        CachePostExclusion::excludePostFromCache($postId);
        $GLOBALS['post'] = get_post($postId);

        $instance->setHeaders([get_post($postId)]);
        do_action('send_headers');
        $headers = FullPageCacheHeaders::getMockHeaders();

        $this->assertContains('No-cache-trigger: 3', $headers);
        $this->assertContains('Cache-Control: max-age=0,no-cache,s-maxage=0', $headers);
        $this->assertContains('Pragma: no-cache', $headers);
        unset($GLOBALS['post']);
    }

    public function testThatCacheHeadersGetSetEvenThoHtmlCacheIsInActive()
    {
        $instance = $this->setupHeaderTest();

        $instance->setHeaders([get_post(1)]);
        do_action('send_headers');

        $headers = FullPageCacheHeaders::getMockHeaders();
        $this->assertContains('No-cache-trigger: 1', $headers);
        $this->assertContains('Cache-Control: max-age=0,no-cache,s-maxage=0', $headers);
        $this->assertContains('Pragma: no-cache', $headers);
    }

    /**
     * @dataProvider commentAuthorCookiePrefixes
     */
    public function testThatPageIsNotCachedForReturningCommenter(string $cookiePrefix)
    {
        $_COOKIE[$cookiePrefix . COOKIEHASH] = 'test';
        try {
            $headers = $this->getHeadersForNewPost();
        } finally {
            unset($_COOKIE[$cookiePrefix . COOKIEHASH]);
        }

        $this->assertContains('No-cache-trigger: 4', $headers);
        $this->assertContains('Cache-Control: max-age=0,no-cache,s-maxage=0', $headers);
        $this->assertNotContains('Pragma: public', $headers);
    }

    public function commentAuthorCookiePrefixes(): array
    {
        return [
            'name' => ['comment_author_'],
            'email' => ['comment_author_email_'],
            'url' => ['comment_author_url_'],
        ];
    }

    public function testThatPreviewOfUnapprovedCommentIsNotCached()
    {
        $headers = $this->getHeadersForNewPost(['unapproved' => 1, 'moderation-hash' => 'test']);

        $this->assertContains('No-cache-trigger: 4', $headers);
        $this->assertContains('Cache-Control: max-age=0,no-cache,s-maxage=0', $headers);
        $this->assertNotContains('Pragma: public', $headers);
    }

    public function testThatPageIsStillCachedWithoutCommentAuthorCookies()
    {
        // The cache headers can't be sent here since header_remove() fails after PHPUnit output, so check the action.
        add_filter('sb_optimizer_fpc_send_sb_cache_headers', '__return_false');
        $previousCacheCount = did_action('sb_optimizer_fpc_cache_headers');
        $headers = $this->getHeadersForNewPost();
        remove_filter('sb_optimizer_fpc_send_sb_cache_headers', '__return_false');

        $this->assertGreaterThan($previousCacheCount, did_action('sb_optimizer_fpc_cache_headers'));
        $this->assertNotContains('No-cache-trigger: 4', $headers);
    }

    /**
     * Visit a new post with HTML Cache active, and return only the headers set during that visit.
     */
    private function getHeadersForNewPost(array $queryArgs = []): array
    {
        FullPageCacheSettings::htmlCacheToggleActive(true);
        $postId = $this->factory()->post->create();
        $instance = $this->setupHeaderTest();
        $previousHeaderCount = count(FullPageCacheHeaders::getMockHeaders());

        $this->go_to(add_query_arg($queryArgs, get_permalink($postId)));
        $instance->setHeaders([get_post($postId)]);

        return array_slice(FullPageCacheHeaders::getMockHeaders(), $previousHeaderCount);
    }

    public function testThatPostGetsCachePurgedWhenAddedToHtmlCacheExclusion()
    {
        add_filter('sb_optimizer_is_hosted_at_servebolt', '__return_true');
        FullPageCache::destroyInstance();
        $this->useQueueBasedCachePurge();
        $this->setUpBogusAcdConfig();
        FullPageCache::getInstance();
        $postId = $this->factory()->post->create();
        $wpObjectQueue = WpObjectQueue::getInstance();
      

        $htmlCachePostExclusion = new HtmlCachePostExclusion();
        $result = $htmlCachePostExclusion->addItemsToHtmlCacheExclusion([
            $postId
        ]);
        $this->assertEquals(1, did_action('sb_optimizer_post_added_to_html_cache_exclusion'));
        $this->assertTrue($result['success']);
        
        $res = ($wpObjectQueue->hasPostInQueue($postId))?'true':'false';
        $this->assertTrue($wpObjectQueue->hasPostInQueue($postId));
        remove_filter('sb_optimizer_is_hosted_at_servebolt', '__return_true');
        FullPageCache::destroyInstance();
    }
}
