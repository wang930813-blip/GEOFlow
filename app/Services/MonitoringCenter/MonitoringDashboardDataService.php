<?php

/**
 * Created by Codex.
 *
 * @Date: 2026-11-02
 *
 * @Time: 17:37:32
 *
 * @UpdateTime: 2026-12-01 16:13:35
 *
 * @Author: cdkay
 *
 * @Email: network@iyuanma.net
 *
 * @File： MonitoringDashboardDataService.php
 *
 * @Description: 为新版监测中心整理现有监测报告和按品牌搜索词筛选的诊断数据。
 */

namespace App\Services\MonitoringCenter;

use App\Models\Admin;
use App\Models\BrandDiagnosisBrandMention;
use App\Models\BrandDiagnosisQuestion;
use App\Models\BrandDiagnosisResult;
use App\Models\BrandDiagnosisRun;
use App\Models\BrandDiagnosisSource;
use App\Models\Site;
use App\Services\BrandDiagnosis\BrandDiagnosisReportAnalytics;
use App\Services\BrandDiagnosis\BrandDiagnosisReportAliasMetrics;
use App\Services\BrandDiagnosis\BrandDiagnosisPlatform;
use App\Support\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class MonitoringDashboardDataService
{
    public const CONVERSATIONS_PER_PAGE = 20;

    private const REPORT_CONVERSATION_LIMIT = 150;

    private const PLATFORM_TOP_SOURCE_LIMIT = 3;

    public function __construct(
        private readonly MonitoringReportDataService $reportDataService,
        private readonly BrandDiagnosisReportAnalytics $diagnosisAnalytics,
        private readonly WorkCitationTrackingService $workCitationTracking,
        private readonly BrandDiagnosisReportAliasMetrics $aliasMetrics,
    ) {}

    /**
     * 获取新版监测中心的报告摘要及当前筛选的诊断明细。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-12-01 12:32:43
     *
     * @Param: Admin $admin 当前已认证管理员
     *
     * @Param: Site|null $site 当前站点
     *
     * @Param: array<string,mixed> $filters 诊断记录、平台、问题和日期筛选条件
     * @Param: int|null $conversationPage 对话页码，空值返回报告明细
     * @Param: int $conversationPerPage 每页对话数量
     * @Param: string $conversationSearch 问题、平台或回答的搜索词
     * @Param: array{page?:int,per_page?:int,search?:string} $citationOptions 作品引用分页和搜索条件
     *
     * @Return: array<string,mixed> 监测报告、品牌诊断和账号上下文
     *
     * @Throws: 无
     */
    public function build(
        Admin $admin,
        ?Site $site = null,
        array $filters = [],
        ?int $conversationPage = null,
        int $conversationPerPage = self::CONVERSATIONS_PER_PAGE,
        string $conversationSearch = '',
        array $citationOptions = []
    ): array {
        $site = $this->resolveSite($admin, $site);
        $enterprise = $this->reportDataService->enterpriseReport($admin, $site, includeSearchRows: false);
        $industry = $this->reportDataService->industryReport($admin, $site);
        $ownerAdminId = $this->ownerAdminId($admin, $site);
        $startDate = is_string($filters['start_date'] ?? null) ? $filters['start_date'] : null;
        $endDate = is_string($filters['end_date'] ?? null) ? $filters['end_date'] : null;
        $records = $this->diagnosisRecords($site, $ownerAdminId, $startDate, $endDate);
        $runId = is_numeric($filters['run_id'] ?? null) ? (int) $filters['run_id'] : null;
        $recordIds = collect($records)->pluck('id')->all();
        if (! is_int($runId) || ! in_array($runId, $recordIds, true)) {
            $runId = isset($records[0]['id']) ? (int) $records[0]['id'] : null;
        }

        $platform = is_string($filters['platform'] ?? null) ? trim($filters['platform']) : '';
        $questionId = is_numeric($filters['question_id'] ?? null) ? (int) $filters['question_id'] : null;
        $latestDiagnosis = $this->latestDiagnosis(
            $site,
            $ownerAdminId,
            $runId,
            $platform !== '' ? $platform : null,
            $questionId,
            $conversationPage,
            $conversationPerPage,
            $conversationSearch,
            $citationOptions
        );
        $diagnosisFilterOptions = (array) ($latestDiagnosis['filter_options'] ?? []);
        $selectedFilters = (array) ($latestDiagnosis['selected_filters'] ?? []);
        if ($latestDiagnosis !== null) {
            unset($latestDiagnosis['filter_options'], $latestDiagnosis['selected_filters']);
        }

        return [
            'context' => $enterprise['context'] ?? [],
            'enterprise' => $enterprise,
            'industry' => $industry,
            'diagnosis_records' => $records,
            'filters' => [
                'run_id' => $latestDiagnosis['id'] ?? null,
                'platform' => $selectedFilters['platform'] ?? '',
                'question_id' => $selectedFilters['question_id'] ?? null,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'platforms' => $diagnosisFilterOptions['platforms'] ?? [],
                'questions' => $diagnosisFilterOptions['questions'] ?? [],
            ],
            'latest_diagnosis' => $latestDiagnosis,
            ...($latestDiagnosis === null ? [
                'work_citations' => $this->citationPayload(
                    $this->workCitationTracking->track(null, $site, $ownerAdminId, collect(), collect(), $citationOptions)
                ),
            ] : []),
        ];
    }

    /**
     * 解析管理员可访问的当前站点，保证 API 登录没有会话站点时仍使用同一数据范围。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-11-02 18:05:28
     *
     * @Param: Admin $admin 当前已认证管理员
     *
     * @Param: Site|null $site 请求级站点
     *
     * @Return: Site|null 可访问站点
     *
     * @Throws: 无
     */
    private function resolveSite(Admin $admin, ?Site $site): ?Site
    {
        $site ??= app(CurrentSite::class)->get();

        if ($site instanceof Site) {
            return $site;
        }

        $site = $admin->sites()->orderBy('sites.id')->first();
        if ($site instanceof Site) {
            return $site;
        }

        return $admin->isSuperAdmin()
            ? Site::query()->orderBy('id')->first()
            : null;
    }

    /**
     * 读取当前站点和管理员范围内符合日期条件的已完成诊断记录。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-03 14:59:24
     *
     * @UpdateTime: 2026-11-03 14:50:35
     *
     * @Param: Site|null $site 当前站点
     *
     * @Param: int $ownerAdminId 数据所有者管理员 ID
     *
     * @Return: list<array<string,mixed>> 已完成诊断记录和摘要指标
     *
     * @Throws: 无
     */
    private function diagnosisRecords(?Site $site, int $ownerAdminId, ?string $startDate, ?string $endDate): array
    {
        if (! $site instanceof Site && $ownerAdminId <= 0) {
            return [];
        }

        return $this->runQuery($site, $ownerAdminId)
            ->where('status', 'completed')
            ->whereNotNull('brand_name')
            ->where('brand_name', '<>', '')
            ->when($startDate !== null, fn (Builder $query): Builder => $query->whereDate('completed_at', '>=', $startDate))
            ->when($endDate !== null, fn (Builder $query): Builder => $query->whereDate('completed_at', '<=', $endDate))
            ->orderByDesc('completed_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get([
                'id', 'brand_name', 'created_at', 'completed_at', 'brand_score', 'mention_rate',
                'average_rank', 'mention_count', 'sentiment_rate', 'total_questions', 'completed_questions',
            ])
            ->map(fn (BrandDiagnosisRun $run): array => [
                'id' => (int) $run->id,
                'brand' => (string) $run->brand_name,
                'created_at' => $run->created_at?->format('Y-m-d H:i:s') ?? '',
                'completed_at' => $run->completed_at?->format('Y-m-d H:i:s') ?? '',
                'summary' => [
                    'brand_score' => (int) ($run->brand_score ?? 0),
                    'mention_rate' => (int) ($run->mention_rate ?? 0),
                    'average_rank' => (float) ($run->average_rank ?? 0),
                    'mention_count' => (int) ($run->mention_count ?? 0),
                    'sentiment_rate' => (int) ($run->sentiment_rate ?? 0),
                    'total_questions' => (int) ($run->total_questions ?? 0),
                    'completed_questions' => (int) ($run->completed_questions ?? 0),
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * @Name: ownerAdminId
     * @Description: 根据已解析站点和登录账号计算无站点时使用的所有者范围。
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-03 14:43:48
     * @UpdateTime: 2026-11-03 14:50:35
     * @Param: Admin $admin 当前已认证管理员
     * @Param: Site|null $site 当前站点
     * @Return int 诊断数据所有者 ID
     * @Throws: 无
     */
    private function ownerAdminId(Admin $admin, ?Site $site): int
    {
        $ownerAdminId = (int) ($site?->owner_admin_id ?: 0);
        if ($ownerAdminId <= 0 && ($admin->isDirectAdmin() || $admin->isSiteUser() || ! $admin->isAgentAdmin())) {
            $ownerAdminId = (int) $admin->id;
        }

        return $ownerAdminId;
    }

    /**
     * 读取当前站点和管理员范围内指定诊断记录，并按平台和问题筛选明细。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-12-01 16:13:35
     *
     * @Param: Site|null $site 当前站点
     *
     * @Param: int $ownerAdminId 数据所有者管理员 ID
     *
     * @Param: int|null $runId 用户选择的诊断记录 ID
     *
     * @Param: string|null $platformKey 用户选择的平台键
     *
     * @Param: int|null $questionId 用户选择的问题 ID
     * @Param: int|null $conversationPage 对话页码，空值返回报告明细
     * @Param: int $conversationPerPage 每页对话数量
     * @Param: string $conversationSearch 对话搜索词
     * @Param: array{page?:int,per_page?:int,search?:string} $citationOptions 作品引用分页和搜索条件
     *
     * @Return: array<string,mixed>|null 品牌诊断摘要和明细
     *
     * @Throws: 无
     */
    private function latestDiagnosis(
        ?Site $site,
        int $ownerAdminId,
        ?int $runId,
        ?string $platformKey,
        ?int $questionId,
        ?int $conversationPage,
        int $conversationPerPage,
        string $conversationSearch,
        array $citationOptions
    ): ?array
    {
        if ((! $site instanceof Site && $ownerAdminId <= 0) || $runId === null) {
            return null;
        }

        $run = $this->runQuery($site, $ownerAdminId)
            ->whereKey($runId)
            ->where('status', 'completed')
            ->with([
                'questions' => fn ($query) => $query
                    ->withoutGlobalScopes(['current_site', 'admin_owner'])
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->with([
                        'results' => fn ($resultQuery) => $resultQuery
                            ->withoutGlobalScopes(['current_site', 'admin_owner'])
                            ->with([
                                'sources' => fn ($sourceQuery) => $sourceQuery->withoutGlobalScopes(['current_site', 'admin_owner']),
                                'brandMentions' => fn ($mentionQuery) => $mentionQuery->withoutGlobalScopes(['current_site', 'admin_owner']),
                            ]),
                    ]),
            ])
            ->first();

        if (! $run instanceof BrandDiagnosisRun) {
            return null;
        }

        $questionOptions = $run->questions
            ->map(fn ($question): array => [
                'id' => (int) $question->id,
                'question' => (string) $question->question,
            ])
            ->values()
            ->all();
        $allResults = $run->questions
            ->flatMap(fn ($question): Collection => $question->results)
            ->values();
        $platformOptions = $allResults
            ->map(fn (BrandDiagnosisResult $result): array => [
                'key' => $this->platformKey((string) $result->platform),
                'label' => BrandDiagnosisPlatform::label((string) $result->platform),
            ])
            ->unique('key')
            ->values()
            ->all();
        $availablePlatformKeys = collect($platformOptions)->pluck('key')->all();
        $availableQuestionIds = collect($questionOptions)->pluck('id')->all();
        $selectedPlatform = is_string($platformKey) && in_array($platformKey, $availablePlatformKeys, true)
            ? $platformKey
            : '';
        $selectedQuestionId = is_int($questionId) && in_array($questionId, $availableQuestionIds, true)
            ? $questionId
            : null;
        $selectedQuestions = $run->questions
            ->when($selectedQuestionId !== null, fn (Collection $questions): Collection => $questions
                ->filter(fn ($question): bool => (int) $question->id === $selectedQuestionId))
            ->values();
        $results = $selectedQuestions
            ->flatMap(fn ($question): Collection => $question->results)
            ->when($selectedPlatform !== '', fn (Collection $items): Collection => $items
                ->filter(fn (BrandDiagnosisResult $result): bool => $this->platformKey((string) $result->platform) === $selectedPlatform))
            ->values();
        $workCitations = $this->workCitationTracking->track($run, $site, $ownerAdminId, $results, $selectedQuestions, $citationOptions);
        $confirmedSources = $results->where('status', 'success')
            ->mapWithKeys(fn (BrandDiagnosisResult $result): array => [
                $result->id => collect($this->workCitationTracking->confirmedSources($result))->uniqueStrict('key'),
            ]);
        // 域名明细与主要引用域名共用提及目标品牌的确认引用样本。
        $brandSources = $results
            ->filter(fn (BrandDiagnosisResult $result): bool => $confirmedSources->get($result->id)?->isNotEmpty()
                && $this->diagnosisAnalytics->conversationBrandMetrics($result)['rate'] > 0)
            ->mapWithKeys(fn (BrandDiagnosisResult $result): array => [
                $result->id => $confirmedSources->get($result->id),
            ]);
        $sourceDomainMatrix = $this->sourceDomainMatrix($results, $brandSources);
        $aliasMentions = $this->aliasMetrics->mentions($run);

        return [
            'id' => (int) $run->id,
            'brand' => (string) $run->brand_name,
            'status' => (string) $run->status,
            'created_at' => $run->created_at?->format('Y-m-d H:i:s') ?? '',
            'completed_at' => $run->completed_at?->format('Y-m-d H:i:s') ?? '',
            'summary' => $this->summary($results, $selectedQuestions, $aliasMentions),
            'advanced_analytics' => $this->diagnosisAnalytics->summarize(
                $run,
                $selectedPlatform !== '' ? $selectedPlatform : null,
                $selectedQuestionId,
                $aliasMentions,
            ),
            'platforms' => $this->platforms($results, $aliasMentions),
            'questions' => $this->questions($selectedQuestions, $selectedPlatform, $aliasMentions),
            'sources' => $this->sources($results, $brandSources),
            'platform_sources' => $this->platformSources($results, $confirmedSources),
            'source_domain_matrix' => $sourceDomainMatrix,
            'source_domain_rankings' => $this->sourceDomainRankings($sourceDomainMatrix, $results, $confirmedSources),
            ...$this->conversations(
                $results,
                $run->questions,
                $workCitations['owned_source_urls'],
                $conversationPage,
                $conversationPerPage,
                $conversationSearch
            ),
            ...$this->citationPayload($workCitations),
            'filter_options' => [
                'platforms' => $platformOptions,
                'questions' => $questionOptions,
            ],
            'selected_filters' => [
                'platform' => $selectedPlatform,
                'question_id' => $selectedQuestionId,
            ],
        ];
    }

    /**
     * @Name: sourceDomainRankings
     * @Description: 对各模型的全部域名返回总引用和带品牌引用次数，按总引用降序、域名升序排列。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 15:12:27
     * @UpdateTime: 2026-12-01 16:13:35
     * @Param: list<array{domain:string,brand_citation_count:int,platform_count:int,platform_counts:array<string,int>}> $domainRows 当前筛选范围内的域名引用统计
     * @Param: Collection<int,BrandDiagnosisResult> $results 当前筛选范围内的回答
     * @Param: Collection<int,Collection<int,array{key:string,url:string,domain:string,index:string}>> $confirmedSources 每条成功回答去重后的确认引用
     * @Return: array<string,list<array{domain:string,citation_count:int,brand_citation_count:int}>> 按平台键索引的域名排名
     * @Throws: 无
     */
    private function sourceDomainRankings(array $domainRows, Collection $results, Collection $confirmedSources): array
    {
        $rankings = array_fill_keys(BrandDiagnosisPlatform::keys(), []);
        $citationCounts = [];
        foreach ($results as $result) {
            $platform = $this->platformKey((string) $result->platform);
            foreach ($confirmedSources->get($result->id, []) as $source) {
                $domain = $this->sourceHostname($source['domain'], $source['url']);
                if ($domain !== '') {
                    $rankings[$platform] ??= [];
                    $citationCounts[$platform][$domain] = ($citationCounts[$platform][$domain] ?? 0) + 1;
                }
            }
        }

        // 域名按筛选范围统一列出，带品牌次数沿用域名明细中的平台统计。
        $platforms = array_keys($rankings);
        foreach ($domainRows as $row) {
            $domain = $row['domain'];
            foreach ($platforms as $platform) {
                $rankings[$platform][] = [
                    'domain' => $domain,
                    'citation_count' => $citationCounts[$platform][$domain] ?? 0,
                    'brand_citation_count' => $row['platform_counts'][$platform] ?? 0,
                ];
            }
        }

        return array_map(
            static fn (array $rows): array => collect($rows)->sortBy([['citation_count', 'desc'], ['domain', 'asc']])->values()->all(),
            $rankings
        );
    }

    /**
     * @Name: platformSources
     * @Description: 按模型统计成功回答、含引用回答、引用次数和域名分布，同一回答的相同链接只计一次。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 14:33:05
     * @UpdateTime: 2026-12-01 15:05:25
     * @Param: Collection<int,BrandDiagnosisResult> $results 当前筛选范围内预载来源的回答
     * @Param: Collection<int,Collection<int,array{key:string,url:string,domain:string,index:string}>> $confirmedSources 每条成功回答去重后的确认引用
     * @Return: list<array<string,mixed>> 各模型的信源统计和引用最多的域名
     * @Throws: 无
     */
    private function platformSources(Collection $results, Collection $confirmedSources): array
    {
        return $results
            ->groupBy(fn (BrandDiagnosisResult $result): string => $this->platformKey((string) $result->platform))
            ->map(function (Collection $platformResults, string $platform) use ($confirmedSources): array {
                $answers = $platformResults->where('status', 'success');
                $citedAnswerCount = 0;
                $citationCount = 0;
                $domains = [];

                foreach ($answers as $answer) {
                    $sources = $confirmedSources->get($answer->id);
                    $citedAnswerCount += (int) $sources->isNotEmpty();
                    $citationCount += $sources->count();
                    foreach ($sources as $source) {
                        // 仅归并常见的 www 前缀，保留各业务子域名。
                        $host = rtrim(strtolower((string) parse_url($source['url'], PHP_URL_HOST)), '.');
                        $domain = Str::startsWith($host, 'www.') ? substr($host, 4) : $host;
                        $domains[$domain] ??= ['domain' => $domain, 'citation_count' => 0, 'url' => $source['url']];
                        $domains[$domain]['citation_count']++;
                    }
                }

                return [
                    'platform_key' => $platform,
                    'platform' => BrandDiagnosisPlatform::label($platform),
                    'answer_count' => $answers->count(),
                    'cited_answer_count' => $citedAnswerCount,
                    'citation_count' => $citationCount,
                    'domain_count' => count($domains),
                    'top_sources' => collect($domains)
                        ->sortBy([['citation_count', 'desc'], ['domain', 'asc']])
                        ->take(self::PLATFORM_TOP_SOURCE_LIMIT)
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @Name: sourceDomainMatrix
     * @Description: 按域名统计提及目标品牌的成功回答中各模型的确认引用，保留零引用域名。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 15:05:25
     * @UpdateTime: 2026-12-01 15:48:33
     * @Param: Collection<int,BrandDiagnosisResult> $results 当前筛选范围内预载引用和品牌提及的回答
     * @Param: Collection<int,Collection<int,array{key:string,url:string,domain:string,index:string}>> $brandSources 提及目标品牌的回答及其去重后的确认引用
     * @Return: list<array{domain:string,brand_citation_count:int,platform_count:int,platform_counts:array<string,int>}> 域名及各模型引用统计
     * @Throws: 无
     */
    private function sourceDomainMatrix(Collection $results, Collection $brandSources): array
    {
        $domains = [];
        $emptyCounts = array_fill_keys(BrandDiagnosisPlatform::keys(), 0);
        foreach ($results as $result) {
            // 为当前范围内返回过的域名建立行，引用证据缺失时保留 0。
            foreach ($result->sources as $source) {
                $domain = $this->sourceHostname((string) $source->domain, (string) $source->url);
                if ($domain !== '') {
                    $domains[$domain] ??= $emptyCounts;
                }
            }

            $sources = $brandSources->get($result->id);
            if ($sources === null) {
                continue;
            }

            $platform = $this->platformKey((string) $result->platform);
            foreach ($sources as $source) {
                $domain = $this->sourceHostname($source['domain'], $source['url']);
                if ($domain !== '') {
                    $domains[$domain][$platform] = ($domains[$domain][$platform] ?? 0) + 1;
                }
            }
        }

        return collect($domains)
            ->map(static fn (array $counts, string $domain): array => [
                'domain' => $domain,
                'brand_citation_count' => array_sum($counts),
                'platform_count' => count(array_filter($counts)),
                'platform_counts' => $counts,
            ])
            ->sortBy([['brand_citation_count', 'desc'], ['domain', 'asc']])
            ->values()
            ->all();
    }

    /**
     * @Name: sourceDomain
     * @Description: 获取来源列表的域名分组键，优先采用已存域名，缺失时使用链接的主机名。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 15:48:33
     * @UpdateTime: 2026-12-01 15:48:33
     * @Param: string $domain 来源记录保存的域名
     * @Param: string $url 来源链接
     * @Return: string 来源列表的域名分组键
     * @Throws: 无
     */
    private function sourceDomain(string $domain, string $url): string
    {
        $domain = trim($domain);

        return $domain !== '' ? $domain : (string) parse_url(trim($url), PHP_URL_HOST);
    }

    /**
     * @Name: sourceHostname
     * @Description: 优先读取已存域名，缺失时取来源链接的主机名，保留各子域名。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 15:05:25
     * @UpdateTime: 2026-12-01 15:05:25
     * @Param: string $domain 已保存的来源域名
     * @Param: string $url 完整来源链接
     * @Return: string 归一化后的域名，无法读取时为空
     * @Throws: 无
     */
    private function sourceHostname(string $domain, string $url): string
    {
        $host = rtrim(strtolower(trim($domain)), '.');

        return $host !== '' ? $host : rtrim(strtolower((string) parse_url(trim($url), PHP_URL_HOST)), '.');
    }

    /**
     * @Name: citationPayload
     * @Description: 输出监测中心、报告和开放平台共用的作品引用字段，有分页时包含分页信息。
     *
     * @Author: cdkay
     * @CreateTime: 2026-12-01 12:32:43
     * @UpdateTime: 2026-12-01 12:32:43
     * @Param: array<string,mixed> $workCitations 作品追踪数据
     * @Return: array<string,mixed> 作品列表、统计及分页
     * @Throws: 无
     */
    private function citationPayload(array $workCitations): array
    {
        return [
            'citations' => $workCitations['items'],
            'citation_summary' => $workCitations['summary'],
            ...($workCitations['pagination'] !== null ? ['citations_pagination' => $workCitations['pagination']] : []),
        ];
    }

    /**
     * 按现有站点和管理员所有者范围查询品牌诊断任务。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-11-03 14:08:08
     *
     * @Param: Site|null $site 当前站点
     *
     * @Param: int $ownerAdminId 所有者管理员 ID
     *
     * @Return: Builder<BrandDiagnosisRun> 品牌诊断查询
     *
     * @Throws: 无
     */
    private function runQuery(?Site $site, int $ownerAdminId): Builder
    {
        return BrandDiagnosisRun::query()
            ->withoutGlobalScopes(['current_site', 'admin_owner'])
            ->when($site instanceof Site, fn (Builder $query): Builder => $query->where('site_id', (int) $site->id))
            ->when(! ($site instanceof Site) && $ownerAdminId > 0, fn (Builder $query): Builder => $query->where('owner_admin_id', $ownerAdminId));
    }

    /**
     * @Name: summary
     * @Description: 按当前诊断筛选范围计算提及表现，并按全部成功回答汇总舆情分布。
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-03 14:59:24
     * @UpdateTime: 2026-11-25 18:19:32
     * @Param: Collection<int,BrandDiagnosisResult> $results 当前筛选后的结果
     * @Param: Collection<int,BrandDiagnosisQuestion> $questions 当前诊断的问题
     * @Return: array<string,int|float|array<string,int|null>> 当前筛选条件下的诊断指标
     * @Throws: 无
     */
    private function summary(Collection $results, Collection $questions, ?Collection $aliasMentions = null): array
    {
        $successfulResults = $results->where('status', 'success');
        $targetMentions = $successfulResults
            ->flatMap(fn (BrandDiagnosisResult $result): Collection => $result->brandMentions)
            ->filter(fn (BrandDiagnosisBrandMention $mention): bool => (bool) $mention->is_target_brand);
        $successfulAnswerCount = $successfulResults->count();
        $totalResults = max(1, $successfulAnswerCount);

        if ($targetMentions->isEmpty()) {
            $targetResults = $successfulResults->where('brand_mentioned', true);
            $mentionRate = (int) round($targetResults->count() * 100 / $totalResults);
            $mentionCount = (int) $targetResults->sum('mention_count');
            $averageRank = (float) ($targetResults->where('mention_rank', '>', 0)->avg('mention_rank') ?: 0);
            $sentimentRows = $targetResults;
        } else {
            $mentionedResultCount = $targetMentions->pluck('result_id')->filter()->unique()->count();
            $mentionRate = (int) round($mentionedResultCount * 100 / $totalResults);
            $mentionCount = (int) $targetMentions->sum('mention_count');
            $averageRank = (float) ($targetMentions->where('mention_rank', '>', 0)->avg('mention_rank') ?: 0);
            $sentimentRows = $targetMentions;
        }

        // 品牌得分使用目标品牌提及的情绪，报告舆情分布使用筛选后的全部成功回答。
        $sentimentRate = $sentimentRows->isNotEmpty()
            ? (int) round($sentimentRows->whereIn('sentiment', ['positive', 'neutral'])->count() * 100 / $sentimentRows->count())
            : 0;

        $average = $this->aliasMetrics->calculate($successfulResults, $aliasMentions);
        if ($average !== null) {
            $mentionRate = $average['mention_rate'];
            $mentionCount = $average['mention_count'];
            $averageRank = (float) ($average['average_rank'] ?? 0);
            $sentimentRate = (int) round($average['sentiment_rate'] ?? 0);
        }

        $rankScore = $averageRank > 0 ? max(0, 100 - (($averageRank - 1) * 5)) : 0;
        $brandScore = (int) min(100, round(
            ($mentionRate * 0.75)
            + ($mentionCount * 0.1)
            + ($rankScore * 0.1)
            + ($sentimentRate * 0.05)
        ));

        return [
            'brand_score' => $brandScore,
            'mention_rate' => $mentionRate,
            'average_rank' => round($averageRank, 2),
            'mention_count' => $mentionCount,
            'sentiment_rate' => $sentimentRate,
            'sentiment_breakdown' => $this->sentimentBreakdown($successfulResults),
            'successful_answer_count' => $successfulAnswerCount,
            'total_questions' => $questions->count(),
            'completed_questions' => $successfulResults->pluck('question_id')->filter()->unique()->count(),
        ];
    }

    /**
     * @Name: sentimentBreakdown
     * @Description: 根据成功回答的原始分类计数计算占比，每一类仅在计算完成后取整。
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-25 18:19:32
     * @UpdateTime: 2026-11-25 18:19:32
     *
     * @Param: Collection<int,BrandDiagnosisResult> $successfulResults 当前范围内的成功回答
     * @Return: array{positive:int|null,neutral:int|null,negative:int|null} 三类舆情占比，无成功回答时返回空值
     */
    private function sentimentBreakdown(Collection $successfulResults): array
    {
        $total = $successfulResults->count();
        $counts = $successfulResults->countBy('sentiment');
        $breakdown = [];

        foreach (['positive', 'neutral', 'negative'] as $sentiment) {
            $breakdown[$sentiment] = $total > 0
                ? (int) round($counts->get($sentiment, 0) * 100 / $total)
                : null;
        }

        return $breakdown;
    }

    /**
     * 汇总最近诊断的平台对话、提及率、平均排名和情绪数据。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-11-25 18:19:32
     *
     * @Param: Collection<int,BrandDiagnosisResult> $results 诊断结果
     *
     * @Return: list<array<string,mixed>> 平台指标
     *
     * @Throws: 无
     */
    private function platforms(Collection $results, ?Collection $aliasMentions = null): array
    {
        return $results
            ->where('status', 'success')
            ->groupBy(fn (BrandDiagnosisResult $result): string => $this->platformKey((string) $result->platform))
            ->map(function (Collection $platformResults, string $platform) use ($aliasMentions): array {
                $mentions = $platformResults
                    ->flatMap(fn (BrandDiagnosisResult $result): Collection => $result->brandMentions)
                    ->filter(fn (BrandDiagnosisBrandMention $mention): bool => (bool) $mention->is_target_brand);
                $total = $platformResults->count();
                $mentionedResultCount = $mentions->isNotEmpty()
                    ? $mentions->pluck('result_id')->filter()->unique()->count()
                    : $platformResults->where('brand_mentioned', true)->count();
                $ranked = $mentions->pluck('mention_rank')->filter(fn ($rank): bool => (int) $rank > 0);
                $sentiment = $this->sentimentBreakdown($platformResults);
                $average = $this->aliasMetrics->calculate($platformResults, $aliasMentions);

                return [
                    'platform_key' => $platform,
                    'platform' => BrandDiagnosisPlatform::label($platform),
                    'total' => $total,
                    'mentioned' => $average['mentioned'] ?? $mentionedResultCount,
                    'mention_rate' => $average['mention_rate'] ?? ($total > 0 ? (int) round($mentionedResultCount * 100 / $total) : 0),
                    'average_rank' => $average !== null
                        ? round((float) ($average['average_rank'] ?? 0), 2)
                        : ($ranked->isNotEmpty() ? round((float) $ranked->avg(), 2) : 0),
                    'positive_rate' => $sentiment['positive'],
                    'neutral_rate' => $sentiment['neutral'],
                    'negative_rate' => $sentiment['negative'],
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    /**
     * @Name: questions
     * @Description: 输出筛选后的问题、平台提及率以及按成功回答统计的提及、推荐和正面评价指标。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-11-30 14:54:12
     *
     * @Param: Collection<int,BrandDiagnosisQuestion> $questions 当前诊断的问题
     *
     * @Param: string $platformKey 用户选择的平台键，空字符串表示全部平台
     *
     * @Return: list<array<string,mixed>> 问题摘要
     *
     * @Throws: 无
     */
    private function questions(Collection $questions, string $platformKey, ?Collection $aliasMentions = null): array
    {
        return $questions->map(function ($question) use ($platformKey, $aliasMentions): array {
            $results = $question->results
                ->when($platformKey !== '', fn (Collection $items): Collection => $items
                    ->filter(fn (BrandDiagnosisResult $result): bool => $this->platformKey((string) $result->platform) === $platformKey));
            $successfulResults = $results->where('status', 'success');
            $metrics = $this->diagnosisAnalytics->questionMetrics($successfulResults, $aliasMentions);
            $platformRates = $successfulResults
                ->groupBy(fn (BrandDiagnosisResult $result): string => $this->platformKey((string) $result->platform))
                ->map(function (Collection $platformResults) use ($aliasMentions): int|float {
                    $average = $this->aliasMetrics->calculate($platformResults, $aliasMentions);
                    if ($average !== null) {
                        return $average['mention_rate'];
                    }

                    $targetMentionRows = $platformResults
                        ->flatMap(fn (BrandDiagnosisResult $result): Collection => $result->brandMentions)
                        ->filter(fn (BrandDiagnosisBrandMention $mention): bool => (bool) $mention->is_target_brand);
                    $mentioned = $targetMentionRows->isNotEmpty()
                        ? $targetMentionRows->pluck('result_id')->filter()->unique()->count()
                        : $platformResults->where('brand_mentioned', true)->count();

                    return $platformResults->isNotEmpty()
                        ? (int) round($mentioned * 100 / $platformResults->count())
                        : 0;
                })
                ->all();

            return [
                'id' => (int) $question->id,
                'rank' => (int) $question->sort_order,
                'question' => (string) $question->question,
                'status' => (string) $question->status,
                'result_count' => $successfulResults->count(),
                'mention_rate' => $successfulResults->isNotEmpty()
                    ? ($aliasMentions === null
                        ? (int) round($metrics['mention_count'] * 100 / $successfulResults->count())
                        : round($metrics['mention_count'] * 100 / $successfulResults->count(), 1))
                    : 0,
                'platform_rates' => $platformRates,
                ...$metrics,
            ];
        })->values()->all();
    }

    /**
     * 聚合来源域名及总引用次数，补充提及目标品牌的回答中的确认引用次数。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-12-01 15:48:33
     *
     * @Param: Collection<int,BrandDiagnosisResult> $results 诊断结果
     * @Param: Collection<int,Collection<int,array{key:string,url:string,domain:string,index:string}>> $brandSources 提及目标品牌的回答及其去重后的确认引用
     *
     * @Return: list<array<string,mixed>> 来源明细
     *
     * @Throws: 无
     */
    private function sources(Collection $results, Collection $brandSources): array
    {
        $rows = $results
            ->flatMap(fn (BrandDiagnosisResult $result): Collection => $result->sources)
            ->filter(fn (BrandDiagnosisSource $source): bool => trim((string) ($source->url ?? $source->domain ?? '')) !== '');
        $total = max(1, $rows->count());
        $brandCitationCounts = $brandSources->flatten(1)->countBy(
            fn (array $source): string => $this->sourceDomain($source['domain'], $source['url'])
        );

        return $rows
            ->groupBy(fn (BrandDiagnosisSource $source): string => $this->sourceDomain((string) $source->domain, (string) $source->url))
            ->map(function (Collection $sourceRows, string $domain) use ($total, $brandCitationCounts): array {
                $first = $sourceRows->first();

                return [
                    'name' => (string) ($first?->title ?: $domain),
                    'domain' => $domain,
                    'type' => (string) ($first?->source_type ?: '内容'),
                    'citations' => $sourceRows->count(),
                    'brand_citation_count' => $brandCitationCounts->get($domain, 0),
                    'share' => round($sourceRows->count() * 100 / $total, 1),
                    'url' => (string) ($first?->url ?? ''),
                ];
            })
            ->sortByDesc('citations')
            ->values()
            ->take(50)
            ->all();
    }

    /**
     * 补充目标品牌指标、原始采样序号及自发作品引用标记，按提及率与时间排序后截取对话。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-12-01 12:14:25
     *
     * @Param: Collection<int,BrandDiagnosisResult> $results 诊断筛选范围内的全部对话
     * @Param: Collection<int,BrandDiagnosisQuestion> $questions 当前诊断的全部问题，按原始顺序排列
     * @Param: array<int,array<string,true>> $ownedSourceUrls 按回答编号归集的自发作品链接
     * @Param: int|null $page 对话页码，空值返回报告明细
     * @Param: int $perPage 每页对话数量
     * @Param: string $search 对话搜索词
     *
     * @Return: array<string,mixed> 对话列表及分页信息
     *
     * @Throws: 无
     */
    private function conversations(
        Collection $results,
        Collection $questions,
        array $ownedSourceUrls,
        ?int $page,
        int $perPage,
        string $search
    ): array {
        // 先按原始问题顺序生成采样序号，筛选、排序和翻页时复用该序号。
        $samples = $questions->values()->mapWithKeys(
            fn (BrandDiagnosisQuestion $question, int $index): array => [
                (int) $question->id => ['question' => (string) $question->question, 'sample_index' => $index + 1],
            ]
        );
        $matching = $results->when($search !== '', fn (Collection $items): Collection => $items
            ->filter(fn (BrandDiagnosisResult $result): bool => mb_stripos(implode(' ', [
                $samples[$result->question_id]['question'],
                BrandDiagnosisPlatform::label((string) $result->platform),
                strip_tags((string) $result->answer),
            ]), $search, 0, 'UTF-8') !== false));
        $brandMetrics = $matching->mapWithKeys(fn (BrandDiagnosisResult $result): array => [
            $result->id => $this->diagnosisAnalytics->conversationBrandMetrics($result),
        ]);

        // 使用对话原始时间排序，编号用于稳定同一时刻的分页边界。
        $ordered = $matching->sortBy(fn (BrandDiagnosisResult $result): array => [
            -$brandMetrics[$result->id]['rate'],
            ($result->checked_at ?? $result->created_at)?->getTimestamp() ?? PHP_INT_MAX,
            (int) $result->id,
        ]);
        $visible = $page === null ? $ordered->take(self::REPORT_CONVERSATION_LIMIT) : $ordered->forPage($page, $perPage);
        $payload = [
            'conversations' => $visible->map(fn (BrandDiagnosisResult $result): array => [
                ...$samples[$result->question_id],
                'platform' => BrandDiagnosisPlatform::label((string) $result->platform),
                'platform_key' => $this->platformKey((string) $result->platform),
                'status' => (string) $result->status,
                'time' => ($result->checked_at ?? $result->created_at)?->format('Y-m-d H:i') ?? '',
                ...$brandMetrics[$result->id],
                'answer' => strip_tags((string) $result->answer),
                'sources' => $this->conversationSources($result, $ownedSourceUrls[$result->id] ?? []),
            ])->values()->all(),
            'conversation_count' => $results->count(),
        ];

        if ($page !== null) {
            $total = $matching->count();
            $payload['conversations_pagination'] = [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage)),
            ];
        }

        return $payload;
    }

    /**
     * @Name: conversationSources
     * @Description: 返回当前回答的引用链接及自发作品标记，按完整地址去重并保持采集顺序。
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-26 17:33:08
     * @UpdateTime: 2026-12-01 12:14:25
     *
     * @Param: BrandDiagnosisResult $result 当前平台的单条回答
     * @Param: array<string,true> $ownedSourceUrls 当前回答中命中的自发作品链接
     * @Return: list<array{title:string,url:string,domain:string,type:string,is_owned_work:bool}> 当前回答的来源
     * @Throws: 无
     */
    private function conversationSources(BrandDiagnosisResult $result, array $ownedSourceUrls): array
    {
        return $result->sources
            ->sortBy('id')
            ->map(static function (BrandDiagnosisSource $source) use ($ownedSourceUrls): array {
                $url = trim((string) $source->url);

                return [
                    'title' => trim((string) $source->title) ?: $url,
                    'url' => $url,
                    'domain' => trim((string) $source->domain) ?: (string) parse_url($url, PHP_URL_HOST),
                    'type' => trim((string) $source->source_type),
                    'is_owned_work' => isset($ownedSourceUrls[$url]),
                ];
            })
            ->filter(static fn (array $source): bool => Str::isUrl($source['url'], ['http', 'https']))
            ->uniqueStrict('url')
            ->values()
            ->all();
    }

    /**
     * @Name: platformKey
     *
     * @Description: 统一元宝、文心一言和通义千问的平台键，便于监测中心分组展示。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-02 17:37:32
     *
     * @UpdateTime: 2026-11-02 18:05:28
     *
     * @Param: string $platform 品牌诊断平台标识
     *
     * @Return: string 新版监测中心平台键
     *
     * @Throws: 无
     */
    private function platformKey(string $platform): string
    {
        return match (strtolower(trim($platform))) {
            'tencent_yuanbao' => 'yuanbao',
            'ernie' => 'wenxin',
            'tongyi' => 'qianwen',
            default => strtolower(trim($platform)),
        };
    }
}
