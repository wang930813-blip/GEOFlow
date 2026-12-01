<?php

/**
 * Created by Codex.
 * @Date: 2026-11-30
 * @Time: 09:39:19
 * @UpdateTime: 2026-12-01 10:57:36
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
     * @Description: 通过开放平台读取引用，覆盖媒体链接、官网、引用角标、租户隔离及重复引用。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:24:55
     * @UpdateTime: 2026-11-30 11:24:55
     * @Return: void
     */
    public function test_open_platform_matches_confirmed_citations_to_owned_publications(): void
    {
        [$owner, $site] = $this->createSite('作品所有者');
        [$otherOwner, $otherSite] = $this->createSite('外部作品所有者');
        $article = $this->createArticle($site, $owner, '自有文章');
        $article->update(['status' => 'published', 'published_at' => now()->subDay()]);
        $otherArticle = $this->createArticle($otherSite, $otherOwner, '外部文章');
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

        $token = $this->applicationToken($owner, $site, ['citations:read']);
        $headers = ['Authorization' => 'Bearer '.$token];
        $endpoint = '/api/v1/open-platform/citations?run_id='.$run->id;

        $this->getJson($endpoint, $headers)
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.summary.citation_count', 2)
            ->assertJsonPath('data.summary.article_count', 1)
            ->assertJsonPath('data.summary.platform_count', 2)
            ->assertJsonPath('data.items.0.article_id', (int) $article->id)
            ->assertJsonPath('data.items.0.article_citation_count', 2)
            ->assertJsonPath('data.items.0.question_id', (int) $question->id)
            ->assertJsonPath('data.items.0.result_id', (int) $answer->id)
            ->assertJsonPath('data.items.0.question', $question->question)
            ->assertJsonPath('data.items.0.answer', $answer->answer)
            ->assertJsonPath('data.items.0.publication_url', $publication->published_url)
            ->assertJsonPath('data.items.0.citation_index', 1)
            ->assertJsonPath('data.items.1.category', '自有官网');

        $this->getJson($endpoint.'&platform=qianwen', $headers)
            ->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.summary.citation_count', 0);
    }

    /**
     * @Name: 验证逐题指标
     * @Description: 校验逐题提及、推荐和情感计数，覆盖历史回答、平台筛选、零命中及无样本结果。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 14:56:23
     * @UpdateTime: 2026-11-30 14:56:23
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
                'mention_rank' => $rank,
                'sentiment' => $sentiment,
            ]);
            if ($platform === 'doubao') {
                $result->brandMentions()->createMany([
                    $scope + ['question_id' => $question->id, 'platform' => $platform, 'brand_name' => '清川科技', 'is_target_brand' => true, 'mention_rank' => 1, 'sentiment' => 'positive'],
                    $scope + ['question_id' => $question->id, 'platform' => $platform, 'brand_name' => '清川', 'is_target_brand' => true, 'mention_rank' => 2, 'sentiment' => 'positive'],
                ]);
            }
        }
        $emptyQuestion->results()->create($scope + [
            'platform' => 'doubao', 'status' => 'failed', 'brand_mentioned' => true, 'mention_rank' => 1, 'sentiment' => 'positive',
        ]);

        $headers = ['Authorization' => 'Bearer '.$this->applicationToken($owner, $site, ['reports:read', 'mentions:read'])];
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
    }

    /**
     * @Name: 验证报告和监测中心对话顺序
     * @Description: 检查报告、对话和监测中心接口都先选出最近一百条对话，再按时间从早到晚返回，并验证筛选后可导出 PDF。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 10:36:30
     * @UpdateTime: 2026-12-01 10:57:36
     * @Return: void 无返回值
     * @Throws: 无
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function monitoring_and_open_platform_return_latest_conversations_in_reverse_order(): void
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
        foreach (range(0, 100) as $minutesAgo) {
            $question = $run->questions()->create($identity + [
                'question' => '品牌诊断问题 '.$minutesAgo,
                'sort_order' => $minutesAgo + 1,
                'status' => 'completed',
            ]);
            $question->results()->create($identity + [
                'platform' => $minutesAgo < 2 ? 'deepseek' : 'doubao',
                'status' => 'success',
                'checked_at' => $latestTime->copy()->subMinutes($minutesAgo),
            ]);
        }

        $token = $this->applicationToken($owner, $site, ['reports:read', 'conversations:read']);
        $headers = ['Authorization' => 'Bearer '.$token];
        $query = '?run_id='.$run->id;
        $reportRows = $this->getJson('/api/v1/open-platform/report'.$query, $headers)
            ->assertOk()->assertJsonCount(100, 'data.report.conversations')->json('data.report.conversations');
        $conversationRows = $this->getJson('/api/v1/open-platform/conversations'.$query, $headers)
            ->assertOk()->json('data.items');

        $this->assertSame($reportRows, $conversationRows);
        $expectedTimes = array_map(
            static fn (int $minutesAgo): string => $latestTime->copy()->subMinutes($minutesAgo)->format('Y-m-d H:i'),
            range(99, 0),
        );
        $this->assertSame($expectedTimes, array_column($conversationRows, 'time'));

        $monitorToken = $this->postJson('/api/v1/monitor/auth/login', [
            'username' => $owner->username,
            'password' => $password,
        ])->assertOk()->json('data.token');
        $monitorHeaders = ['Authorization' => 'Bearer '.$monitorToken];
        $dashboardRows = $this->getJson('/api/v1/monitor/dashboard'.$query, $monitorHeaders)
            ->assertOk()->json('data.dashboard.latest_diagnosis.conversations');
        $this->assertSame($reportRows, $dashboardRows);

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
