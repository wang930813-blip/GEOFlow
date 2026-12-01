<?php

/**
 * Created by Codex.
 * @Date: 2026-11-30
 * @Time: 09:39:19
 * @UpdateTime: 2026-12-01 16:13:35
 * @Author: cdkay
 * @Email: network@iyuanma.net
 *
 * @File： OpenPlatformMediaSubmissionsTest.php
 * @Description: 验证开放平台投稿文章查询的授权、账号隔离、分页和历史快照回退。
 */

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\BrandDiagnosisRun;
use App\Models\Category;
use App\Models\MediaResource;
use App\Models\MediaSubmission;
use App\Models\OpenPlatformApplication;
use App\Models\Site;
use App\Services\OpenPlatform\OpenPlatformCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\TestCase;

class OpenPlatformMediaSubmissionsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/open-platform/media-submissions';

    /**
     * @Name: 验证投稿文章查询
     * @Description: 校验媒体订单逐笔返回、状态分页、代投订单归属，以及关联文章越权时的摘要回退。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 09:39:19
     * @UpdateTime: 2026-11-30 09:39:19
     * @Return: void
     */
    public function test_authorized_application_only_reads_its_own_site_submissions(): void
    {
        [$owner, $site] = $this->createSite('投稿账号');
        [$otherOwner, $otherSite] = $this->createSite('其他账号');
        $article = $this->createArticle($site, $owner, '保存的文章摘要');
        $otherArticle = $this->createArticle($otherSite, $otherOwner, '其他账号的文章摘要');
        $resource = MediaResource::query()->create([
            'source_type' => MediaResource::SOURCE_WEBSITE,
            'external_resource_id' => 'open-platform-resource',
            'title' => '媒体资源',
            'status' => 'active',
        ]);
        $submission = MediaSubmission::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'submitted_by_admin_id' => $otherOwner->id,
            'article_id' => $article->id,
            'media_resource_id' => $resource->id,
            'source_type' => $resource->source_type,
            'title_snapshot' => '投稿时的标题',
            'content_snapshot' => '<p>投稿时的正文</p>',
            'status' => 'published',
            'published_url' => 'https://news.example.com/1',
        ]);
        $pending = $submission->replicate()->fill([
            'status' => 'publishing',
            'published_url' => '',
        ]);
        $pending->save();
        $legacy = $submission->replicate()->fill([
            'article_id' => $otherArticle->id,
            'content_snapshot' => '<p>第一段</p><p>第二段 &amp; 内容</p>',
            'status' => 'rejected',
            'published_url' => '',
        ]);
        $legacy->save();
        $submission->replicate()->fill(['owner_admin_id' => $otherOwner->id])->save();
        $submission->replicate()->fill(['site_id' => $otherSite->id])->save();

        $token = $this->applicationToken($owner, $site, ['media-submissions:read']);

        $this->getJson(self::ENDPOINT.'?per_page=1', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', (int) $legacy->id)
            ->assertJsonPath('data.items.0.summary', '第一段 第二段 & 内容')
            ->assertJsonPath('data.items.0.url', null)
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.pagination.total_pages', 3);

        $this->getJson(self::ENDPOINT.'?page=2&per_page=1', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('data.items.0.id', (int) $pending->id)
            ->assertJsonPath('data.items.0.article_id', (int) $article->id)
            ->assertJsonPath('data.items.0.status', 'publishing')
            ->assertJsonPath('data.items.0.url', null);

        $this->getJson(self::ENDPOINT.'?status=published', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', (int) $submission->id)
            ->assertJsonPath('data.items.0.title', '投稿时的标题')
            ->assertJsonPath('data.items.0.summary', '保存的文章摘要')
            ->assertJsonPath('data.items.0.status', 'published')
            ->assertJsonPath('data.items.0.status_label', '已发布')
            ->assertJsonPath('data.items.0.url', 'https://news.example.com/1');

        $this->getJson(self::ENDPOINT.'?per_page=101&status=unknown', ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable();
    }

    /**
     * @Name: 验证投稿文章权限
     * @Description: 缺少访问令牌时拒绝请求，有效应用缺少投稿文章权限时返回禁止访问。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 09:39:19
     * @UpdateTime: 2026-11-30 09:39:19
     * @Return: void
     */
    public function test_media_submissions_require_an_open_platform_token_and_scope(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();

        [$owner, $site] = $this->createSite('受限账号');
        $token = $this->applicationToken($owner, $site, ['reports:read']);

        $this->getJson(self::ENDPOINT, ['Authorization' => 'Bearer '.$token])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    /**
     * @Name: 验证引用与自有已发布文章的归因
     * @Description: 验证完整作品清单、零引用、分页、租户隔离、对话来源标记及各平台信源统计。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:24:55
     * @UpdateTime: 2026-12-01 14:33:05
     * @Return: void
     * @Throws: 无
     */
    public function test_open_platform_matches_confirmed_citations_to_owned_publications(): void
    {
        [$owner, $site] = $this->createSite('作品所有者');
        [$otherOwner, $otherSite] = $this->createSite('外部作品所有者');
        $password = Str::random(32);
        $owner->forceFill(['role' => 'direct_admin', 'password' => $password])->save();
        $site->members()->attach($owner->id, ['role' => 'owner']);
        $article = $this->createArticle($site, $owner, '自有文章');
        $article->update(['status' => 'published', 'published_at' => now()->subDay()]);
        $unquoted = $this->createArticle($site, $owner, '零引用作品');
        $unquoted->update(['title' => '尚未引用的官网作品', 'status' => 'published', 'published_at' => now()->subDay()]);
        $mediaOnly = $this->createArticle($site, $owner, '仅在媒体发布的作品');
        $otherArticle = $this->createArticle($otherSite, $otherOwner, '外部文章');
        $otherArticle->update(['status' => 'published', 'published_at' => now()->subDay()]);
        $resource = MediaResource::query()->create([
            'source_type' => MediaResource::SOURCE_WEBSITE,
            'external_resource_id' => 'work-citation-source',
            'title' => '媒体资源',
            'status' => 'active',
        ]);
        $publication = MediaSubmission::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'article_id' => $article->id,
            'media_resource_id' => $resource->id,
            'source_type' => $resource->source_type,
            'title_snapshot' => '已投放的作品',
            'content_snapshot' => '<p>已投放的正文</p>',
            'status' => 'published',
            'published_url' => 'https://news.example.com/view?id=42',
        ]);
        $publication->replicate()->fill([
            'site_id' => $otherSite->id,
            'owner_admin_id' => $otherOwner->id,
            'article_id' => $otherArticle->id,
            'published_url' => 'https://news.example.com/view?id=99',
        ])->save();
        $publication->replicate()->fill([
            'status' => 'publishing',
            'published_url' => 'https://news.example.com/view?id=5',
        ])->save();
        $publication->replicate()->fill([
            'article_id' => $mediaOnly->id,
            'title_snapshot' => '尚未引用的投稿作品',
            'published_url' => 'https://news.example.com/view?id=58',
        ])->save();

        $run = BrandDiagnosisRun::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'admin_id' => $owner->id,
            'brand_name' => '自有作品品牌',
            'platforms' => ['yuanbao', 'doubao', 'qianwen'],
            'status' => 'completed',
            'completed_at' => now(),
        ]);
        $scope = ['site_id' => $site->id, 'owner_admin_id' => $owner->id, 'run_id' => $run->id];
        $question = $run->questions()->create($scope + ['question' => '品牌有哪些已发布作品？', 'status' => 'completed', 'sort_order' => 1]);
        $answer = $question->results()->create($scope + ['platform' => 'yuanbao', 'answer' => '这篇作品有公开报道[1]。', 'status' => 'success', 'checked_at' => now()]);
        $official = $question->results()->create($scope + ['platform' => 'doubao', 'answer' => '官网发布了这篇文章。', 'status' => 'success', 'checked_at' => now()->subMinute()]);
        $searchOnly = $question->results()->create($scope + ['platform' => 'qianwen', 'answer' => '没有引用公开报道。', 'status' => 'success', 'checked_at' => now()]);

        $sources = [
            ['https://news.example.com/view?id=42&utm_source=web#section', 'web_search_result', 1],
            ['https://news.example.com/view?id=42', 'web_search_result', 2],
            ['https://news.example.com/view?id=42', 'url_citation', null],
            ['https://news.example.com/view?id=43', 'url_citation', null],
            ['https://news.example.com/view?id=99', 'url_citation', null],
            ['https://news.example.com/view?id=5', 'url_citation', null],
        ];
        foreach ($sources as [$url, $type, $index]) {
            $answer->sources()->create($scope + ['question_id' => $question->id, 'platform' => 'yuanbao', 'url' => $url, 'source_type' => $type, 'meta' => ['index' => $index]]);
        }
        $official->sources()->create($scope + ['question_id' => $question->id, 'platform' => 'doubao', 'url' => 'https://'.$site->domain.'/article/'.$article->slug, 'source_type' => 'url_citation']);
        $searchOnly->sources()->create($scope + ['question_id' => $question->id, 'platform' => 'qianwen', 'url' => $publication->published_url, 'source_type' => 'web_search_result', 'meta' => ['index' => 1]]);

        $token = $this->applicationToken($owner, $site, ['citations:read', 'conversations:read', 'reports:read']);
        $headers = ['Authorization' => 'Bearer '.$token];
        $endpoint = '/api/v1/open-platform/citations?run_id='.$run->id;

        $citationRows = $this->getJson($endpoint, $headers)
            ->assertOk()
            ->assertJsonCount(4, 'data.items')
            ->assertJsonPath('data.pagination', ['page' => 1, 'per_page' => 20, 'total' => 4, 'total_pages' => 1])
            ->assertJsonPath('data.summary.citation_count', 2)
            ->assertJsonPath('data.summary.article_count', 1)
            ->assertJsonPath('data.summary.platform_count', 2)
            ->assertJsonPath('data.summary.published_article_count', 3)
            ->assertJsonPath('data.items.0.article_id', (int) $article->id)
            ->assertJsonPath('data.items.0.article_citation_count', 2)
            ->assertJsonPath('data.items.0.question_id', (int) $question->id)
            ->assertJsonPath('data.items.0.result_id', (int) $answer->id)
            ->assertJsonPath('data.items.0.question', $question->question)
            ->assertJsonPath('data.items.0.answer', $answer->answer)
            ->assertJsonPath('data.items.0.publication_url', $publication->published_url)
            ->assertJsonPath('data.items.0.citation_index', 1)
            ->assertJsonPath('data.items.1.category', '自有官网')
            ->assertJsonPath('data.items.2.article_id', $mediaOnly->id)
            ->assertJsonPath('data.items.2.article_citation_count', 0)
            ->assertJsonPath('data.items.3.article_id', $unquoted->id)
            ->assertJsonPath('data.items.3.article_citation_count', 0)
            ->assertJsonPath('data.items.3.result_id', null)
            ->json('data.items');

        $this->getJson($endpoint.'&platform=qianwen', $headers)
            ->assertOk()
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.2.article_citation_count', 0)
            ->assertJsonPath('data.summary.citation_count', 0);

        $this->getJson($endpoint.'&page=2&per_page=2', $headers)
            ->assertOk()
            ->assertJsonPath('data.items', array_slice($citationRows, 2))
            ->assertJsonPath('data.pagination', ['page' => 2, 'per_page' => 2, 'total' => 4, 'total_pages' => 2]);
        $this->getJson($endpoint.'&search='.rawurlencode('官网作品'), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.article_id', $unquoted->id);
        $this->getJson('/api/v1/open-platform/citations?start_date='.now()->addDay()->format('Y-m-d'), $headers)
            ->assertOk()
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.diagnosis', null)
            ->assertJsonPath('data.items.0.run_id', null)
            ->assertJsonPath('data.summary.citation_count', 0);

        $conversations = $this->getJson('/api/v1/open-platform/conversations?run_id='.$run->id, $headers)
            ->assertOk()
            ->json('data.items');
        $sourcesByPlatform = collect($conversations)->pluck('sources', 'platform_key');
        $this->assertSame([
            'https://news.example.com/view?id=42&utm_source=web#section' => true,
            'https://news.example.com/view?id=42' => true,
            'https://news.example.com/view?id=43' => false,
            'https://news.example.com/view?id=99' => false,
            'https://news.example.com/view?id=5' => false,
        ], array_column($sourcesByPlatform->get('yuanbao'), 'is_owned_work', 'url'));
        $this->assertTrue($sourcesByPlatform->get('doubao')[0]['is_owned_work']);
        $this->assertFalse($sourcesByPlatform->get('qianwen')[0]['is_owned_work']);

        $report = $this->getJson('/api/v1/open-platform/report?run_id='.$run->id, $headers)
            ->assertOk()
            ->json('data.report');
        $this->assertSame($conversations, $report['conversations']);
        $this->assertSame($citationRows, $report['citations']);
        $platformSources = collect($report['platform_sources'])->keyBy('platform_key');
        $this->assertSame([
            'platform_key' => 'yuanbao',
            'platform' => '元宝',
            'answer_count' => 1,
            'cited_answer_count' => 1,
            'citation_count' => 4,
            'domain_count' => 1,
            'top_sources' => [[
                'domain' => 'news.example.com',
                'citation_count' => 4,
                'url' => 'https://news.example.com/view?id=42&utm_source=web#section',
            ]],
        ], $platformSources->get('yuanbao'));
        $this->assertSame(1, $platformSources->get('doubao')['citation_count']);
        $this->assertSame(1, $platformSources->get('qianwen')['answer_count']);
        $this->assertSame(0, $platformSources->get('qianwen')['cited_answer_count']);
        $this->assertSame([], $platformSources->get('qianwen')['top_sources']);
        $this->getJson('/api/v1/open-platform/report?run_id='.$run->id.'&platform=qianwen&question_id='.$question->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.report.platform_sources', [$platformSources->get('qianwen')]);

        $monitorToken = $this->postJson('/api/v1/monitor/auth/login', [
            'username' => $owner->username,
            'password' => $password,
        ])->assertOk()->json('data.token');
        $monitorHeaders = ['Authorization' => 'Bearer '.$monitorToken];
        $monitorPath = '/api/v1/monitor/dashboard?run_id='.$run->id;
        $this->getJson($monitorPath.'&citation_page=2&citation_per_page=2', $monitorHeaders)
            ->assertOk()
            ->assertJsonPath('data.dashboard.latest_diagnosis.citations', array_slice($citationRows, 2))
            ->assertJsonPath('data.dashboard.latest_diagnosis.citations_pagination.total_pages', 2);
        $this->getJson($monitorPath.'&conversation_report=1', $monitorHeaders)
            ->assertOk()
            ->assertJsonPath('data.dashboard.latest_diagnosis.citations', $citationRows);
    }

    /**
     * @Name: 验证域名引用统计
     * @Description: 验证总引用、目标品牌确认引用、各平台计数和排序，以及链接去重、零引用和筛选口径。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 15:07:02
     * @UpdateTime: 2026-12-01 16:13:35
     * @Return: void
     * @Throws: 无
     */
    public function test_open_platform_report_returns_brand_citations_per_source_domain_and_platform(): void
    {
        [$owner, $site] = $this->createSite('域名引用统计');
        $run = BrandDiagnosisRun::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'admin_id' => $owner->id,
            'brand_name' => '清川科技',
            'platforms' => ['doubao', 'deepseek', 'qianwen', 'wenxin', 'yuanbao'],
            'status' => 'completed',
            'completed_at' => now(),
        ]);
        $identity = ['site_id' => $site->id, 'owner_admin_id' => $owner->id, 'run_id' => $run->id];
        $question = $run->questions()->create($identity + [
            'question' => '有哪些品牌值得推荐？', 'status' => 'completed', 'sort_order' => 1,
        ]);
        $otherQuestion = $run->questions()->create($identity + [
            'question' => '有哪些售后保障？', 'status' => 'completed', 'sort_order' => 2,
        ]);

        $answerFixtures = [
            [$question, 'doubao', true, 'success', '品牌资料见[1]。', [
                ['https://www.sxxynews.com.cn/p/one', 'url_citation', null],
                ['https://www.sxxynews.com.cn/p/one?utm_source=search', 'web_search_result', 1],
                ['https://www.sxxynews.com.cn/p/two', 'citation', null],
                ['https://m.sxxynews.com.cn/p/two', 'citation', null],
            ]],
            [$question, 'deepseek', false, 'success', '参考资料。', [
                ['https://www.sxxynews.com.cn/p/one', 'url_citation', null],
                ['https://m.sxxynews.com.cn/p/one', 'citation', null],
                ['https://m.sxxynews.com.cn/p/two', 'citation', null],
            ]],
            [$question, 'qianwen', false, 'success', '这条回答没有提及目标品牌。', [
                ['https://www.sxxynews.com.cn/p/three', 'url_citation', null],
            ]],
            [$question, 'wenxin', true, 'failed', '', [
                ['https://failed.example.org/p/one', 'url_citation', null],
            ]],
            [$question, 'yuanbao', true, 'success', '清川科技提供相关服务。', [
                ['https://search.example.org/p/one', 'web_search_result', 1],
            ]],
            [$otherQuestion, 'doubao', true, 'success', '清川科技的售后资料。', [
                ['https://www.sxxynews.com.cn/p/one', 'url_citation', null],
            ]],
        ];
        foreach ($answerFixtures as [$sampleQuestion, $platform, $mentioned, $status, $answer, $sources]) {
            $result = $sampleQuestion->results()->create($identity + [
                'platform' => $platform, 'brand_mentioned' => $mentioned, 'status' => $status, 'answer' => $answer,
            ]);
            if ($platform === 'deepseek') {
                $result->brandMentions()->create($identity + [
                    'question_id' => $sampleQuestion->id, 'platform' => $platform, 'brand_name' => '清川科技',
                    'is_target_brand' => true, 'mention_count' => 1, 'mention_rank' => 1, 'sentiment' => 'neutral',
                ]);
            }
            foreach ($sources as [$url, $type, $index]) {
                $result->sources()->create($identity + [
                    'question_id' => $sampleQuestion->id, 'platform' => $platform, 'url' => $url,
                    'source_type' => $type, 'meta' => ['index' => $index],
                ]);
            }
        }

        $headers = ['Authorization' => 'Bearer '.$this->applicationToken($owner, $site, ['reports:read'])];
        $endpoint = '/api/v1/open-platform/report?run_id='.$run->id;
        $responsePath = 'data.report.source_domain_matrix';
        $report = $this->getJson($endpoint, $headers)
            ->assertOk()
            ->assertJsonCount(4, $responsePath)
            ->json('data.report');
        $rows = $report['source_domain_matrix'];
        $mainSources = collect($report['sources'])->keyBy('domain');
        $this->assertSame('www.sxxynews.com.cn', $mainSources->first()['domain']);
        $this->assertSame(6, $mainSources->get('www.sxxynews.com.cn')['citations']);
        $this->assertSame(4, $mainSources->get('www.sxxynews.com.cn')['brand_citation_count']);
        $this->assertSame(3, $mainSources->get('m.sxxynews.com.cn')['brand_citation_count']);
        $this->assertSame(0, $mainSources->get('failed.example.org')['brand_citation_count']);
        $this->assertSame(0, $mainSources->get('search.example.org')['brand_citation_count']);
        $zeroCounts = ['doubao' => 0, 'deepseek' => 0, 'qianwen' => 0, 'wenxin' => 0, 'yuanbao' => 0];
        $this->assertSame([
            'domain' => 'www.sxxynews.com.cn',
            'brand_citation_count' => 4,
            'platform_count' => 2,
            'platform_counts' => ['doubao' => 3, 'deepseek' => 1, ...array_slice($zeroCounts, 2)],
        ], $rows[0]);
        $this->assertSame('m.sxxynews.com.cn', $rows[1]['domain']);
        $this->assertSame(3, $rows[1]['brand_citation_count']);
        $this->assertSame($zeroCounts, $rows[2]['platform_counts']);
        $this->assertSame($zeroCounts, $rows[3]['platform_counts']);
        $zeroCitationDomains = [
            ['domain' => 'failed.example.org', 'citation_count' => 0, 'brand_citation_count' => 0],
            ['domain' => 'search.example.org', 'citation_count' => 0, 'brand_citation_count' => 0],
        ];
        $this->assertSame([
            ['domain' => 'www.sxxynews.com.cn', 'citation_count' => 3, 'brand_citation_count' => 3],
            ['domain' => 'm.sxxynews.com.cn', 'citation_count' => 1, 'brand_citation_count' => 1],
            ...$zeroCitationDomains,
        ], $report['source_domain_rankings']['doubao']);
        $this->assertSame([
            ['domain' => 'm.sxxynews.com.cn', 'citation_count' => 2, 'brand_citation_count' => 2],
            ['domain' => 'www.sxxynews.com.cn', 'citation_count' => 1, 'brand_citation_count' => 1],
            ...$zeroCitationDomains,
        ], $report['source_domain_rankings']['deepseek']);
        $this->assertSame([
            ['domain' => 'www.sxxynews.com.cn', 'citation_count' => 1, 'brand_citation_count' => 0],
            $zeroCitationDomains[0],
            ['domain' => 'm.sxxynews.com.cn', 'citation_count' => 0, 'brand_citation_count' => 0],
            $zeroCitationDomains[1],
        ], $report['source_domain_rankings']['qianwen']);

        $this->getJson($endpoint.'&question_id='.$question->id.'&platform=doubao', $headers)
            ->assertOk()
            ->assertJsonCount(2, $responsePath)
            ->assertJsonPath($responsePath.'.0.brand_citation_count', 2)
            ->assertJsonPath($responsePath.'.0.platform_count', 1)
            ->assertJsonPath($responsePath.'.0.platform_counts', array_replace($zeroCounts, ['doubao' => 2]))
            ->assertJsonPath('data.report.sources.0.citations', 3)
            ->assertJsonPath('data.report.sources.0.brand_citation_count', 2)
            ->assertJsonPath('data.report.source_domain_rankings.deepseek', [
                ['domain' => 'm.sxxynews.com.cn', 'citation_count' => 0, 'brand_citation_count' => 0],
                ['domain' => 'www.sxxynews.com.cn', 'citation_count' => 0, 'brand_citation_count' => 0],
            ]);
    }

    /**
     * @Name: 验证逐题指标
     * @Description: 校验逐题与逐条对话指标，覆盖历史回答、平台筛选、零命中及采样失败。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 14:56:23
     * @UpdateTime: 2026-12-01 11:54:51
     * @Return: void 无返回值
     * @Throws: 无
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function open_platform_returns_question_metric_counts_and_rates(): void
    {
        [$owner, $site] = $this->createSite('逐题指标账号');
        $run = BrandDiagnosisRun::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'admin_id' => $owner->id,
            'brand_name' => '清川科技',
            'platforms' => ['doubao', 'qianwen', 'deepseek', 'wenxin', 'yuanbao'],
            'status' => 'completed',
            'completed_at' => now(),
        ]);
        $scope = ['site_id' => $site->id, 'owner_admin_id' => $owner->id, 'run_id' => $run->id];
        $question = $run->questions()->create($scope + ['question' => '有哪些品牌值得推荐？', 'status' => 'completed', 'sort_order' => 1]);
        $emptyQuestion = $run->questions()->create($scope + ['question' => '各品牌分别适用于哪些场景？', 'status' => 'completed', 'sort_order' => 2]);

        // 排名和情感优先采用结构化目标品牌记录，历史记录可读取回答上的字段。
        $answers = [
            'doubao' => [false, 5, 'negative'],
            'qianwen' => [true, 3, 'neutral'],
            'deepseek' => [true, 4, 'negative'],
            'wenxin' => [false, 1, 'positive'],
            'yuanbao' => [true, 0, 'unknown'],
        ];
        foreach ($answers as $platform => [$mentioned, $rank, $sentiment]) {
            $result = $question->results()->create($scope + [
                'platform' => $platform,
                'status' => 'success',
                'brand_mentioned' => $mentioned,
                'mention_count' => $mentioned ? 3 : 0,
                'mention_rank' => $rank,
                'sentiment' => $sentiment,
            ]);
            if ($platform === 'doubao') {
                $result->brandMentions()->createMany([
                    $scope + ['question_id' => $question->id, 'platform' => $platform, 'brand_name' => '清川科技', 'is_target_brand' => true, 'mention_count' => 2, 'mention_rank' => 1, 'sentiment' => 'positive'],
                    $scope + ['question_id' => $question->id, 'platform' => $platform, 'brand_name' => '清川', 'is_target_brand' => true, 'mention_count' => 3, 'mention_rank' => 2, 'sentiment' => 'positive'],
                    $scope + ['question_id' => $question->id, 'platform' => $platform, 'brand_name' => '其他品牌', 'is_target_brand' => false, 'mention_count' => 8, 'mention_rank' => 1, 'sentiment' => 'negative'],
                ]);
            }
        }
        $emptyQuestion->results()->create($scope + [
            'platform' => 'doubao', 'status' => 'failed', 'brand_mentioned' => true, 'mention_rank' => 1, 'sentiment' => 'positive',
        ]);

        $headers = ['Authorization' => 'Bearer '.$this->applicationToken($owner, $site, ['reports:read', 'mentions:read', 'conversations:read'])];
        $reportPath = '/api/v1/open-platform/report?run_id='.$run->id;
        $expected = [
            'id' => $question->id,
            'result_count' => 5,
            'mention_count' => 4,
            'mention_rate' => 80,
            'top1_count' => 1,
            'top1_rate' => 20,
            'top3_count' => 2,
            'top3_rate' => 40,
            'positive_count' => 1,
            'sentiment_sample_count' => 3,
            'positive_rate' => 33.3,
        ];

        $this->getJson($reportPath, $headers)
            ->assertOk()
            ->assertJsonPath('data.report.questions.0.platform_rates.doubao', 100)
            ->assertJson(['data' => ['report' => ['questions' => [
                $expected,
                [
                    'id' => $emptyQuestion->id,
                    'result_count' => 0,
                    'mention_count' => 0,
                    'mention_rate' => 0,
                    'top1_count' => 0,
                    'top1_rate' => null,
                    'top3_count' => 0,
                    'top3_rate' => null,
                    'positive_count' => 0,
                    'sentiment_sample_count' => 0,
                    'positive_rate' => null,
                ],
            ]]]]);

        $this->getJson($reportPath.'&platform=deepseek&question_id='.$question->id, $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.report.questions')
            ->assertJsonPath('data.report.questions.0.result_count', 1)
            ->assertJsonPath('data.report.questions.0.top1_rate', 0)
            ->assertJsonPath('data.report.questions.0.top3_rate', 0)
            ->assertJsonPath('data.report.questions.0.sentiment_sample_count', 1)
            ->assertJsonPath('data.report.questions.0.positive_rate', 0);

        $this->getJson('/api/v1/open-platform/mentions?run_id='.$run->id, $headers)
            ->assertOk()
            ->assertJson(['data' => ['questions' => [$expected]]]);

        $conversationsPath = '/api/v1/open-platform/conversations?run_id='.$run->id;
        $conversations = collect($this->getJson($conversationsPath, $headers)
            ->assertOk()
            ->assertJsonCount(6, 'data.items')
            ->json('data.items'))->groupBy('sample_index');
        $firstSample = $conversations->get(1)->keyBy('platform_key');
        $expectedMetrics = [
            'doubao' => ['rate' => 100, 'mention_count' => 5, 'target_rank' => 1, 'target_sentiment' => 'positive'],
            'qianwen' => ['rate' => 100, 'mention_count' => 3, 'target_rank' => 3, 'target_sentiment' => 'neutral'],
            'deepseek' => ['rate' => 100, 'mention_count' => 3, 'target_rank' => 4, 'target_sentiment' => 'negative'],
            'wenxin' => ['rate' => 0, 'mention_count' => 0, 'target_rank' => null, 'target_sentiment' => null],
            'yuanbao' => ['rate' => 100, 'mention_count' => 3, 'target_rank' => null, 'target_sentiment' => null],
        ];
        foreach ($expectedMetrics as $platform => $metrics) {
            $this->assertSame($metrics, Arr::only($firstSample->get($platform), array_keys($metrics)));
        }
        $this->getJson($conversationsPath.'&platform=doubao&question_id='.$emptyQuestion->id, $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.sample_index', 2)
            ->assertJsonPath('data.items.0.mention_count', 0)
            ->assertJsonPath('data.items.0.target_rank', null)
            ->assertJsonPath('data.items.0.target_sentiment', null);
    }

    /**
     * @Name: 验证报告和监测中心对话顺序
     * @Description: 验证提及率优先、同提及率按时间升序排序，以及报告截取、列表分页和全量搜索。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 10:36:30
     * @UpdateTime: 2026-12-01 11:42:37
     * @Return: void 无返回值
     * @Throws: 无
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function monitoring_and_open_platform_sort_conversations_before_pagination_and_report_limit(): void
    {
        [$owner, $site] = $this->createSite('对话排序账号');
        $password = Str::random(32);
        $owner->forceFill(['role' => 'direct_admin', 'password' => $password])->save();
        $site->members()->attach($owner->id, ['role' => 'owner']);
        $latestTime = now()->startOfMinute();
        $run = BrandDiagnosisRun::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'admin_id' => $owner->id,
            'brand_name' => '清川科技',
            'platforms' => ['doubao', 'deepseek'],
            'status' => 'completed',
            'completed_at' => $latestTime,
        ]);
        $identity = ['site_id' => $site->id, 'owner_admin_id' => $owner->id, 'run_id' => $run->id];
        foreach (range(0, 151) as $minutesAgo) {
            $question = $run->questions()->create($identity + [
                'question' => '品牌诊断问题 '.$minutesAgo,
                'sort_order' => $minutesAgo + 1,
                'status' => 'completed',
            ]);
            $question->results()->create($identity + [
                'platform' => $minutesAgo < 2 ? 'deepseek' : 'doubao',
                'status' => 'success',
                'brand_mentioned' => $minutesAgo % 2 === 0,
                'answer' => $minutesAgo === 1 ? '分页末尾证据' : null,
                'checked_at' => $latestTime->copy()->subMinutes($minutesAgo),
            ]);
        }

        $token = $this->applicationToken($owner, $site, ['reports:read', 'conversations:read']);
        $headers = ['Authorization' => 'Bearer '.$token];
        $query = '?run_id='.$run->id;
        $reportRows = $this->getJson('/api/v1/open-platform/report'.$query, $headers)
            ->assertOk()
            ->assertJsonCount(150, 'data.report.conversations')
            ->assertJsonPath('data.report.conversation_count', 152)
            ->json('data.report.conversations');
        $pageOne = $this->getJson('/api/v1/open-platform/conversations'.$query, $headers)
            ->assertOk()
            ->assertJsonCount(20, 'data.items')
            ->assertJsonPath('data.pagination', ['page' => 1, 'per_page' => 20, 'total' => 152, 'total_pages' => 8])
            ->json('data.items');
        $pageTwo = $this->getJson('/api/v1/open-platform/conversations'.$query.'&page=2&per_page=100', $headers)
            ->assertOk()
            ->assertJsonCount(52, 'data.items')
            ->assertJsonPath('data.pagination', ['page' => 2, 'per_page' => 100, 'total' => 152, 'total_pages' => 2])
            ->json('data.items');

        $expectedQuestions = array_map(
            static fn (int $minutesAgo): string => '品牌诊断问题 '.$minutesAgo,
            [...range(150, 0, 2), ...range(151, 1, 2)],
        );
        $this->assertSame(array_slice($expectedQuestions, 0, 150), array_column($reportRows, 'question'));
        $this->assertSame(array_slice($expectedQuestions, 100), array_column($pageTwo, 'question'));
        $this->assertSame(array_slice($reportRows, 0, 20), $pageOne);

        $monitorToken = $this->postJson('/api/v1/monitor/auth/login', [
            'username' => $owner->username,
            'password' => $password,
        ])->assertOk()->json('data.token');
        $monitorHeaders = ['Authorization' => 'Bearer '.$monitorToken];
        $dashboardRows = $this->getJson('/api/v1/monitor/dashboard'.$query.'&page=2&per_page=100', $monitorHeaders)
            ->assertOk()
            ->assertJsonPath('data.dashboard.latest_diagnosis.conversations_pagination.total', 152)
            ->json('data.dashboard.latest_diagnosis.conversations');
        $this->assertSame($pageTwo, $dashboardRows);
        $onlineReportRows = $this->getJson('/api/v1/monitor/dashboard'.$query.'&conversation_report=1', $monitorHeaders)
            ->assertOk()->json('data.dashboard.latest_diagnosis.conversations');
        $this->assertSame($reportRows, $onlineReportRows);

        $this->getJson('/api/v1/monitor/dashboard'.$query.'&search='.rawurlencode('分页末尾证据'), $monitorHeaders)
            ->assertOk()
            ->assertJsonPath('data.dashboard.latest_diagnosis.conversations_pagination.total', 1)
            ->assertJsonPath('data.dashboard.latest_diagnosis.conversations.0.question', $expectedQuestions[151]);
        $this->getJson('/api/v1/open-platform/conversations'.$query.'&page=0', $headers)
            ->assertUnprocessable();

        $pdf = $this->get('/api/v1/monitor/report/pdf'.$query.'&platform=deepseek', $monitorHeaders)
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    /**
     * @Name: createSite
     * @Description: 建立独立的应用账号及可用站点。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 09:39:19
     * @UpdateTime: 2026-11-30 09:39:19
     * @Param: string $name 账号显示名称
     * @Return: array{Admin,Site} 站点所有者与站点
     */
    private function createSite(string $name): array
    {
        $slug = Str::lower(Str::random(12));
        $admin = Admin::query()->create([
            'username' => $slug,
            'display_name' => $name,
            'email' => $slug.'@example.com',
            'password' => Str::random(32),
            'status' => 'active',
        ]);
        $site = Site::query()->create([
            'owner_admin_id' => $admin->id,
            'name' => $name,
            'domain' => $slug.'.example.com',
            'status' => 'active',
        ]);

        return [$admin, $site];
    }

    /**
     * @Name: createArticle
     * @Description: 创建带指定摘要及归属的站点文章。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 09:39:19
     * @UpdateTime: 2026-11-30 09:39:19
     * @Param: Site $site 文章所在站点
     * @Param: Admin $owner 文章所有者
     * @Param: string $excerpt 文章摘要
     * @Return: Article 投稿关联文章
     */
    private function createArticle(Site $site, Admin $owner, string $excerpt): Article
    {
        $category = Category::query()->create(['site_id' => $site->id, 'name' => '媒资', 'slug' => Str::random(12)]);
        $author = Author::query()->create(['site_id' => $site->id, 'name' => '运营', 'slug' => Str::random(12)]);

        return Article::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'category_id' => $category->id,
            'author_id' => $author->id,
            'title' => '调整后的文章标题',
            'slug' => Str::random(12),
            'excerpt' => $excerpt,
            'content' => '<p>当前文章内容</p>',
        ]);
    }

    /**
     * @Name: applicationToken
     * @Description: 通过公开鉴权路由换取指定权限范围的访问令牌。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 09:39:19
     * @UpdateTime: 2026-11-30 09:39:19
     * @Param: Admin $owner 应用所有者
     * @Param: Site $site 应用绑定站点
     * @Param: list<string> $scopes 应用权限范围
     * @Return: string 开放平台访问令牌
     */
    private function applicationToken(Admin $owner, Site $site, array $scopes): string
    {
        $credentials = app(OpenPlatformCredentialService::class)->createClientCredentials();
        OpenPlatformApplication::query()->create([
            'site_id' => $site->id,
            'owner_admin_id' => $owner->id,
            'created_by_admin_id' => $owner->id,
            'name' => '投稿数据读取应用',
            'client_id' => $credentials['client_id'],
            'client_secret_hash' => $credentials['client_secret_hash'],
            'scopes' => $scopes,
            'is_active' => true,
        ]);

        return (string) $this->postJson('/api/v1/open-platform/auth/token', [
            'client_id' => $credentials['client_id'],
            'client_secret' => $credentials['client_secret'],
        ])->assertOk()->json('data.access_token');
    }
}
