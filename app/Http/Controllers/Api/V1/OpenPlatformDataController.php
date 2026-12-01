<?php

/**
 * Created by Codex.
 *
 * @Date: 2026-11-19
 *
 * @Time: 12:11:31
 *
 * @UpdateTime: 2026-12-01 14:33:05
 *
 * @Author: cdkay
 *
 * @Email: network@iyuanma.net
 *
 * @File： OpenPlatformDataController.php
 *
 * @Description: 向授权应用提供当前站点范围内的监测数据和媒资投稿记录。
 */

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\BrandDiagnosisQuestion;
use App\Models\BrandDiagnosisResult;
use App\Models\BrandDiagnosisRun;
use App\Models\MediaSubmission;
use App\Models\OpenPlatformApplication;
use App\Models\Site;
use App\Services\BrandDiagnosis\BrandDiagnosisPlatform;
use App\Services\MonitoringCenter\MonitoringDashboardDataService;
use App\Services\MonitoringCenter\WorkCitationTrackingService;
use App\Support\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OpenPlatformDataController extends BaseApiController
{
    /**
     * 报告数据
     * 返回监测中心报告数据，包含逐题指标、各模型信源和按提及率降序、时间升序排列的前 150 条对话。
     *
     * @Url [GET] /api/v1/open-platform/report
     *      登录 是
     *
     *      筛选参数：
     *      run_id integer 可选 诊断记录编号
     *      platform string 可选 平台键
     *      question_id integer 可选 诊断问题编号
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-12-01 14:33:05
     *
     * @Return JsonResponse 筛选条件、诊断记录摘要和完整报告明细
     *
     * @Throws ApiException|ValidationException 令牌权限不足、记录越权或筛选参数无效
     */
    public function report(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData
    ): JsonResponse {
        $dashboard = $this->filteredDashboard($request, $currentSite, $dashboardData);

        return $this->success($request, [
            'filters' => $dashboard['filters'] ?? [],
            'diagnosis_records' => $dashboard['diagnosis_records'] ?? [],
            'report' => $dashboard['latest_diagnosis'] ?? null,
        ]);
    }

    /**
     * 提及率与排名
     * 返回当前筛选范围内的品牌提及摘要、平台表现、逐题指标及推荐率分析。
     * @Url [GET] /api/v1/open-platform/mentions
     *      登录 是
     *      run_id integer 可选 诊断记录编号；未传时使用日期范围内最新的已完成记录
     *      platform string 可选 平台键
     *      question_id integer 可选 诊断问题编号
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-11-30 14:54:12
     *
     * @Return JsonResponse 筛选条件、诊断摘要、平台提及率、问题排名及推荐率分析
     * @Throws ApiException|ValidationException 令牌权限不足、记录越权或筛选参数无效
     */
    public function mentions(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData
    ): JsonResponse {
        $dashboard = $this->filteredDashboard($request, $currentSite, $dashboardData);
        $diagnosis = $dashboard['latest_diagnosis'] ?? null;

        return $this->success($request, [
            'filters' => $dashboard['filters'] ?? [],
            'diagnosis' => $this->diagnosisMetadata($diagnosis),
            'summary' => $diagnosis['summary'] ?? null,
            'advanced_analytics' => $diagnosis['advanced_analytics'] ?? null,
            'platforms' => $diagnosis['platforms'] ?? [],
            'questions' => $diagnosis['questions'] ?? [],
        ]);
    }

    /**
     * 品牌情绪监测
     * 返回当前筛选范围内的情绪摘要及各平台正向、中性、负向占比。
     * @Url [GET] /api/v1/open-platform/sentiment
     *      登录 是
     *      run_id integer 可选 诊断记录编号；未传时使用日期范围内最新的已完成记录
     *      platform string 可选 平台键
     *      question_id integer 可选 诊断问题编号
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-11-20 10:41:07
     *
     * @Return JsonResponse 筛选条件、诊断摘要和平台情绪占比
     * @Throws ApiException|ValidationException 令牌权限不足、记录越权或筛选参数无效
     */
    public function sentiment(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData
    ): JsonResponse {
        $dashboard = $this->filteredDashboard($request, $currentSite, $dashboardData);
        $diagnosis = $dashboard['latest_diagnosis'] ?? null;
        $platforms = array_map(static fn (array $platform): array => [
            'platform_key' => (string) ($platform['platform_key'] ?? ''),
            'platform' => (string) ($platform['platform'] ?? ''),
            'total' => (int) ($platform['total'] ?? 0),
            'positive_rate' => (int) ($platform['positive_rate'] ?? 0),
            'neutral_rate' => (int) ($platform['neutral_rate'] ?? 0),
            'negative_rate' => (int) ($platform['negative_rate'] ?? 0),
        ], (array) ($diagnosis['platforms'] ?? []));

        return $this->success($request, [
            'filters' => $dashboard['filters'] ?? [],
            'diagnosis' => $this->diagnosisMetadata($diagnosis),
            'summary' => isset($diagnosis['summary']['sentiment_rate'])
                ? ['sentiment_rate' => (int) $diagnosis['summary']['sentiment_rate']]
                : null,
            'platforms' => $platforms,
        ]);
    }

    /**
     * AI 引用来源
     * 返回当前筛选范围内按引用次数排序的去重来源域名及占比。
     * @Url [GET] /api/v1/open-platform/sources
     *      登录 是
     *      run_id integer 可选 诊断记录编号；未传时使用日期范围内最新的已完成记录
     *      platform string 可选 平台键
     *      question_id integer 可选 诊断问题编号
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-11-20 10:41:07
     *
     * @Return JsonResponse 筛选条件、诊断摘要和来源列表
     * @Throws ApiException|ValidationException 令牌权限不足、记录越权或筛选参数无效
     */
    public function sources(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData
    ): JsonResponse {
        $dashboard = $this->filteredDashboard($request, $currentSite, $dashboardData);
        $diagnosis = $dashboard['latest_diagnosis'] ?? null;

        return $this->success($request, [
            'filters' => $dashboard['filters'] ?? [],
            'diagnosis' => $this->diagnosisMetadata($diagnosis),
            'items' => $diagnosis['sources'] ?? [],
        ]);
    }

    /**
     * AI 对话记录
     * 按提及率降序、时间升序分页返回平台问答，包含采样序号、目标品牌提及次数、名次及情感。
     * 每条引用来源通过 is_owned_work 标记是否命中当前账号的已发布作品。
     * @Url [GET] /api/v1/open-platform/conversations
     *      登录 是
     *
     *      分页参数：
     *      page integer 可选 页码，默认 1，最大 1000000
     *      per_page integer 可选 每页条数，默认 20，最大 100
     *
     *      筛选参数：
     *      run_id integer 可选 诊断记录编号；未传时使用日期范围内最新的已完成记录
     *      platform string 可选 平台键
     *      question_id integer 可选 诊断问题编号
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-12-01 12:14:25
     *
     * @Return JsonResponse 筛选条件、诊断摘要、AI 对话列表及分页信息
     * @Throws ApiException|ValidationException 令牌权限不足、记录越权或筛选参数无效
     */
    public function conversations(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData
    ): JsonResponse {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? MonitoringDashboardDataService::CONVERSATIONS_PER_PAGE);
        $dashboard = $this->filteredDashboard($request, $currentSite, $dashboardData, $page, $perPage);
        $diagnosis = $dashboard['latest_diagnosis'] ?? null;

        return $this->success($request, [
            'filters' => $dashboard['filters'] ?? [],
            'diagnosis' => $this->diagnosisMetadata($diagnosis),
            'items' => $diagnosis['conversations'] ?? [],
            'pagination' => $diagnosis['conversations_pagination'] ?? [
                'page' => $page,
                'per_page' => $perPage,
                'total' => 0,
                'total_pages' => 1,
            ],
        ]);
    }

    /**
     * 作品引用追踪
     * 分页返回已发布作品及引用证据，每篇零引用作品返回一条记录。
     * @Url [GET] /api/v1/open-platform/citations
     *      登录 是
     *
     *      分页参数：
     *      page integer 可选 页码，默认 1，最大 1000000
     *      per_page integer 可选 每页条数，默认 20，最大 100
     *
     *      筛选参数：
     *      search string 可选 作品、问题或平台关键词，最长 200 字符
     *      run_id integer 可选 诊断记录编号；未传时使用日期范围内最新的已完成记录
     *      platform string 可选 平台键
     *      question_id integer 可选 诊断问题编号
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-12-01 12:32:43
     *
     * @Return JsonResponse 筛选条件、诊断摘要、引用统计、作品引用列表和分页
     * @Throws ApiException|ValidationException 令牌权限不足、记录越权或筛选参数无效
     */
    public function citations(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData
    ): JsonResponse {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        $dashboard = $this->filteredDashboard($request, $currentSite, $dashboardData, citationOptions: [
            'page' => (int) ($validated['page'] ?? 1),
            'per_page' => (int) ($validated['per_page'] ?? WorkCitationTrackingService::PER_PAGE),
            'search' => trim($validated['search'] ?? ''),
        ]);
        $diagnosis = $dashboard['latest_diagnosis'] ?? null;
        $citations = $diagnosis ?? $dashboard['work_citations'];

        return $this->success($request, [
            'filters' => $dashboard['filters'] ?? [],
            'diagnosis' => $this->diagnosisMetadata($diagnosis),
            'items' => $citations['citations'],
            'summary' => $citations['citation_summary'],
            'pagination' => $citations['citations_pagination'],
        ]);
    }

    /**
     * 投稿文章
     * 按投稿订单返回应用所属账号和站点的文章标题、摘要、投放状态及媒体发布地址。
     * @Url [GET] /api/v1/open-platform/media-submissions
     *      登录 是
     *
     *      分页参数：
     *      page     integer 可选 页码，默认 1
     *      per_page integer 可选 每页条数，默认 20，最大 100
     *
     *      筛选参数：
     *      status   string  可选 投稿状态，未传时返回全部状态
     *
     * @Author: cdkay
     * @CreateTime: 2026-11-30 09:35:37
     * @UpdateTime: 2026-11-30 10:04:58
     *
     * @Return JsonResponse 投稿文章及分页信息，缺少有效发布地址时 url 为 null
     * @Throws ApiException|ValidationException 应用未授权或请求参数无效
     */
    public function mediaSubmissions(Request $request, CurrentSite $currentSite): JsonResponse
    {
        [$application, , $site] = $this->openPlatformContext($request, $currentSite);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', 'in:queued,submitting,submitted,publishing,published,failed,rejected,cancelled,appealing'],
        ]);
        $siteId = (int) $site->id;
        $ownerId = (int) $application->owner_admin_id;
        $status = $filters['status'] ?? null;

        // 投稿订单和关联文章分别校验归属，历史快照可独立提供标题和摘要。
        $paginator = MediaSubmission::query()
            ->withoutGlobalScopes(['current_site', 'admin_owner'])
            ->where('site_id', $siteId)
            ->where('owner_admin_id', $ownerId)
            ->when($status !== null, fn (Builder $query): Builder => $query->where('status', $status))
            ->with(['article' => fn ($query) => $query->withoutGlobalScopes(['current_site', 'admin_owner'])
                ->where('site_id', $siteId)
                ->where('owner_admin_id', $ownerId)
                ->select(['id', 'title', 'excerpt'])])
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), [
                'id', 'article_id', 'title_snapshot', 'content_snapshot', 'status', 'published_url',
            ], 'page', (int) ($filters['page'] ?? 1));

        return $this->success($request, [
            'items' => $paginator->getCollection()->map(function (MediaSubmission $submission): array {
                $url = trim((string) $submission->published_url);
                $summary = trim((string) $submission->article?->excerpt);
                $summary = $summary !== '' ? $summary : (string) $submission->content_snapshot;
                $summary = preg_replace('~</(?:p|div|li|h[1-6]|blockquote)>|<br\s*/?>~i', ' ', $summary) ?? $summary;
                $summary = Str::squish(html_entity_decode(strip_tags($summary), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return [
                    'id' => (int) $submission->id,
                    'article_id' => (int) $submission->article_id,
                    'title' => trim((string) $submission->title_snapshot) ?: (string) $submission->article?->title,
                    'summary' => mb_substr($summary, 0, 200, 'UTF-8'),
                    'status' => (string) $submission->status,
                    'status_label' => $submission->status === 'queued' ? '待提交' : $submission->statusLabel(),
                    'url' => Str::isUrl($url, ['http', 'https']) ? $url : null,
                ];
            })->values()->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'total_pages' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @Name: filteredDashboard
     * @Description: 统一开放平台诊断分析接口的授权范围、筛选校验和站点边界。
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-12-01 12:32:43
     * @Param: Request $request 当前接口请求
     * @Param: CurrentSite $currentSite 当前站点上下文
     * @Param: MonitoringDashboardDataService $dashboardData 监测中心数据服务
     * @Param: int|null $conversationPage 对话页码，空值使用报告明细
     * @Param: int $conversationPerPage 每页对话数量
     * @Param: array{page?:int,per_page?:int,search?:string} $citationOptions 作品引用分页和搜索条件
     * @Return array<string,mixed> 当前账号与站点范围内的标准化监测中心数据
     * @Throws ApiException|ValidationException 记录、问题、平台越权或筛选参数无效
     */
    private function filteredDashboard(
        Request $request,
        CurrentSite $currentSite,
        MonitoringDashboardDataService $dashboardData,
        ?int $conversationPage = null,
        int $conversationPerPage = MonitoringDashboardDataService::CONVERSATIONS_PER_PAGE,
        array $citationOptions = []
    ): array {
        [$application, $admin, $site] = $this->openPlatformContext($request, $currentSite);
        $filters = $this->validateReportFilters($request);
        $dashboard = $dashboardData->build(
            $admin,
            $site,
            $filters,
            $conversationPage,
            $conversationPerPage,
            citationOptions: $citationOptions
        );
        $records = collect($dashboard['diagnosis_records'] ?? []);

        if (isset($filters['run_id']) && ! $records->contains('id', $filters['run_id'])) {
            throw new ApiException('diagnosis_record_not_found', '诊断记录不存在或不属于当前应用', 404);
        }

        $effectiveRunId = $filters['run_id'] ?? (int) ($records->first()['id'] ?? 0);
        if (isset($filters['question_id']) && $effectiveRunId <= 0) {
            throw new ApiException('diagnosis_record_not_found', '当前筛选范围内没有可读取的诊断记录', 404);
        }
        if (isset($filters['question_id']) && $effectiveRunId > 0) {
            $questionExists = $this->questionQuery($application, $site, $effectiveRunId)
                ->whereKey($filters['question_id'])
                ->exists();
            if (! $questionExists) {
                throw new ApiException('diagnosis_question_not_found', '问题不存在或不属于所选诊断记录', 404);
            }
        }

        if (isset($filters['platform']) && $effectiveRunId > 0) {
            $platformExists = BrandDiagnosisResult::query()
                ->withoutGlobalScopes(['current_site', 'admin_owner'])
                ->where('site_id', (int) $site->id)
                ->where('owner_admin_id', (int) $application->owner_admin_id)
                ->where('run_id', $effectiveRunId)
                ->where('platform', $filters['platform'])
                ->exists();
            if (! $platformExists) {
                throw new ApiException('diagnosis_platform_not_found', '平台不属于所选诊断记录', 404);
            }
        }

        return $dashboard;
    }

    /**
     * @Name: diagnosisMetadata
     * @Description: 仅呈现报告所属诊断记录的公开摘要信息，不返回报告其他模块明细。
     * @Author: cdkay
     * @CreateTime: 2026-11-20 10:26:46
     * @UpdateTime: 2026-11-20 10:26:46
     * @Param: array<string,mixed>|null $diagnosis 当前应用授权范围内的诊断数据
     * @Return array<string,mixed>|null 诊断记录标识和时间信息，无记录时返回 null
     * @Throws: 无
     */
    private function diagnosisMetadata(?array $diagnosis): ?array
    {
        if ($diagnosis === null) {
            return null;
        }

        return [
            'id' => (int) ($diagnosis['id'] ?? 0),
            'brand' => (string) ($diagnosis['brand'] ?? ''),
            'status' => (string) ($diagnosis['status'] ?? ''),
            'created_at' => (string) ($diagnosis['created_at'] ?? ''),
            'completed_at' => (string) ($diagnosis['completed_at'] ?? ''),
        ];
    }

    /**
     * 诊断记录列表
     * 分页返回应用所属站点和账号的已完成品牌诊断记录及摘要指标。
     *
     * @Url [GET] /api/v1/open-platform/diagnosis-records
     *      登录 是
     *
     *      分页参数：
     *      page integer 可选 页码，默认 1
     *      per_page integer 可选 每页条数，默认 20，最大 100
     *
     *      筛选参数：
     *      start_date string 可选 诊断完成起始日期，格式 YYYY-MM-DD
     *      end_date string 可选 诊断完成结束日期，格式 YYYY-MM-DD
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Return JsonResponse 诊断记录条目和分页信息
     *
     * @Throws ApiException|ValidationException 令牌权限不足或筛选参数无效
     */
    public function diagnosisRecords(Request $request, CurrentSite $currentSite): JsonResponse
    {
        [$application, , $site] = $this->openPlatformContext($request, $currentSite);
        $filters = $this->validateDateFilters($request, [
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 20);
        $query = $this->runQuery($application, $site)
            ->where('status', 'completed')
            ->whereNotNull('brand_name')
            ->where('brand_name', '<>', '')
            ->when(isset($filters['start_date']), fn (Builder $builder): Builder => $builder->whereDate('completed_at', '>=', $filters['start_date']))
            ->when(isset($filters['end_date']), fn (Builder $builder): Builder => $builder->whereDate('completed_at', '<=', $filters['end_date']))
            ->orderByDesc('completed_at')
            ->orderByDesc('id');
        $paginator = $query->paginate($perPage, [
            'id', 'brand_name', 'created_at', 'completed_at', 'brand_score', 'mention_rate',
            'average_rank', 'mention_count', 'sentiment_rate', 'total_questions', 'completed_questions',
        ], 'page', $page);

        return $this->success($request, [
            'items' => $paginator->getCollection()->map(fn (BrandDiagnosisRun $run): array => [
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
            ])->values()->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'total_pages' => $paginator->lastPage(),
            ],
            'filters' => [
                'start_date' => $filters['start_date'] ?? null,
                'end_date' => $filters['end_date'] ?? null,
            ],
        ]);
    }

    /**
     * 平台字典
     * 返回品牌诊断当前支持的平台键、名称、缩写和图标地址。
     *
     * @Url [GET] /api/v1/open-platform/platforms
     *      登录 是
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Return JsonResponse 支持的平台字典
     *
     * @Throws ApiException 令牌权限不足
     */
    public function platforms(Request $request): JsonResponse
    {
        $items = collect(BrandDiagnosisPlatform::keys())
            ->map(fn (string $platform): array => [
                'key' => $platform,
                'label' => BrandDiagnosisPlatform::label($platform),
                'icon' => BrandDiagnosisPlatform::icon($platform),
                'logo_url' => BrandDiagnosisPlatform::logoUrl($platform),
            ])
            ->all();

        return $this->success($request, ['items' => $items]);
    }

    /**
     * 诊断问题列表
     * 返回所选诊断记录的问题、完成状态和平台回答概况，不包含其他账号的问题。
     *
     * @Url [GET] /api/v1/open-platform/questions
     *      登录 是
     *
     *      筛选参数：
     *      run_id integer 必选 诊断记录编号
     *      platform string 可选 平台键，仅返回该平台有回答的问题
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Return JsonResponse 当前诊断记录的问题和平台回答概况
     *
     * @Throws ApiException|ValidationException 记录越权、令牌权限不足或筛选参数无效
     */
    public function questions(Request $request, CurrentSite $currentSite): JsonResponse
    {
        [$application, , $site] = $this->openPlatformContext($request, $currentSite);
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'min:1'],
            'platform' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $platform = trim((string) ($validated['platform'] ?? ''));
        if ($platform !== '' && ! BrandDiagnosisPlatform::isSupported($platform)) {
            throw ValidationException::withMessages(['platform' => '平台键不受支持']);
        }

        $run = $this->runQuery($application, $site)
            ->whereKey((int) $validated['run_id'])
            ->where('status', 'completed')
            ->first();
        if (! $run instanceof BrandDiagnosisRun) {
            throw new ApiException('diagnosis_record_not_found', '诊断记录不存在或不属于当前应用', 404);
        }

        $questions = $this->questionQuery($application, $site, (int) $run->id)
            ->when($platform !== '', fn (Builder $query): Builder => $query->whereHas('results', function (Builder $resultQuery) use ($application, $site, $platform): void {
                $resultQuery->withoutGlobalScopes(['current_site', 'admin_owner'])
                    ->where('site_id', (int) $site->id)
                    ->where('owner_admin_id', (int) $application->owner_admin_id)
                    ->where('platform', $platform);
            }))
            ->with(['results' => function ($query) use ($application, $site, $platform): void {
                $query->withoutGlobalScopes(['current_site', 'admin_owner'])
                    ->where('site_id', (int) $site->id)
                    ->where('owner_admin_id', (int) $application->owner_admin_id)
                    ->when($platform !== '', fn (Builder $builder): Builder => $builder->where('platform', $platform))
                    ->orderBy('platform')
                    ->select(['id', 'question_id', 'platform', 'status']);
            }])
            ->orderBy('sort_order')
            ->get(['id', 'run_id', 'question', 'question_type', 'sort_order', 'status'])
            ->map(fn (BrandDiagnosisQuestion $question): array => [
                'id' => (int) $question->id,
                'question' => (string) $question->question,
                'question_type' => (string) $question->question_type,
                'sort_order' => (int) $question->sort_order,
                'status' => (string) $question->status,
                'result_count' => $question->results->count(),
                'completed_result_count' => $question->results->where('status', 'success')->count(),
                'platforms' => $question->results
                    ->groupBy('platform')
                    ->map(fn ($results, string $key): array => [
                        'key' => $key,
                        'label' => BrandDiagnosisPlatform::label($key),
                        'status' => (string) ($results->first()->status ?? ''),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return $this->success($request, [
            'run' => [
                'id' => (int) $run->id,
                'brand' => (string) $run->brand_name,
                'completed_at' => $run->completed_at?->format('Y-m-d H:i:s') ?? '',
            ],
            'items' => $questions,
        ]);
    }

    /**
     * @Name: openPlatformContext
     *
     * @Description: 获取已认证应用、账号和绑定站点，拒绝未建立开放平台鉴权上下文的请求。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Param: Request $request 当前请求
     *
     * @Param: CurrentSite $currentSite 当前站点上下文
     *
     * @Return: array{0:OpenPlatformApplication,1:Admin,2:Site} 已认证应用、账号和站点
     *
     * @Throws: ApiException 应用、账号或站点上下文无效
     */
    private function openPlatformContext(Request $request, CurrentSite $currentSite): array
    {
        $application = $request->attributes->get('open_platform_application');
        $admin = auth('admin')->user();
        $site = $currentSite->get();

        if (! $application instanceof OpenPlatformApplication
            || ! $admin instanceof Admin
            || ! $site instanceof Site) {
            throw new ApiException('unauthorized', '开放平台应用未认证', 401);
        }

        return [$application, $admin, $site];
    }

    /**
     * @Name: runQuery
     *
     * @Description: 同时限定站点、数据所有者和完成状态，作为所有开放诊断查询的租户边界。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Param: OpenPlatformApplication $application 已认证应用
     *
     * @Param: Site $site 应用绑定站点
     *
     * @Return: Builder<BrandDiagnosisRun> 当前应用可读取的诊断记录查询
     *
     * @Throws: 无
     */
    private function runQuery(OpenPlatformApplication $application, Site $site): Builder
    {
        return BrandDiagnosisRun::query()
            ->withoutGlobalScopes(['current_site', 'admin_owner'])
            ->where('site_id', (int) $site->id)
            ->where('owner_admin_id', (int) $application->owner_admin_id);
    }

    /**
     * @Name: questionQuery
     *
     * @Description: 以已验证诊断记录为父范围，并显式校验问题所属站点和数据所有者。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Param: OpenPlatformApplication $application 已认证应用
     *
     * @Param: Site $site 应用绑定站点
     *
     * @Param: int $runId 已授权诊断记录编号
     *
     * @Return: Builder<BrandDiagnosisQuestion> 当前应用可读取的问题查询
     *
     * @Throws: 无
     */
    private function questionQuery(OpenPlatformApplication $application, Site $site, int $runId): Builder
    {
        return BrandDiagnosisQuestion::query()
            ->withoutGlobalScopes(['current_site', 'admin_owner'])
            ->where('site_id', (int) $site->id)
            ->where('owner_admin_id', (int) $application->owner_admin_id)
            ->where('run_id', $runId);
    }

    /**
     * @Name: validateReportFilters
     *
     * @Description: 按监测中心报告导出的参数规则校验筛选条件，并阻止非法日期范围。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Param: Request $request 当前请求
     *
     * @Return: array<string,mixed> 标准化报告筛选值
     *
     * @Throws: ValidationException 日期倒置或平台键无效
     */
    private function validateReportFilters(Request $request): array
    {
        $filters = $this->validateDateFilters($request, [
            'run_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'platform' => ['sometimes', 'nullable', 'string', 'max:64'],
            'question_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $platform = trim((string) ($filters['platform'] ?? ''));
        if ($platform !== '' && ! BrandDiagnosisPlatform::isSupported($platform)) {
            throw ValidationException::withMessages(['platform' => '平台键不受支持']);
        }

        return [
            'run_id' => isset($filters['run_id']) ? (int) $filters['run_id'] : null,
            'platform' => $platform !== '' ? $platform : null,
            'question_id' => isset($filters['question_id']) ? (int) $filters['question_id'] : null,
            'start_date' => $filters['start_date'] ?? null,
            'end_date' => $filters['end_date'] ?? null,
        ];
    }

    /**
     * @Name: validateDateFilters
     *
     * @Description: 校验报告和诊断列表共用的完成日期筛选参数及调用方传入的分页规则。
     *
     * @Author: cdkay
     *
     * @CreateTime: 2026-11-19 12:11:31
     *
     * @UpdateTime: 2026-11-19 12:11:31
     *
     * @Param: Request $request 当前请求
     *
     * @Param: array<string,array<int,mixed>> $additionalRules 额外的接口参数规则
     *
     * @Return: array<string,mixed> 已验证筛选参数
     *
     * @Throws: ValidationException 日期格式错误或结束日期早于开始日期
     */
    private function validateDateFilters(Request $request, array $additionalRules = []): array
    {
        $filters = $request->validate([
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            ...$additionalRules,
        ]);
        $startDate = $filters['start_date'] ?? null;
        $endDate = $filters['end_date'] ?? null;
        if (is_string($startDate) && is_string($endDate) && $endDate < $startDate) {
            throw ValidationException::withMessages(['end_date' => '结束日期不能早于开始日期']);
        }

        return $filters;
    }
}
