<?php

/**
 * GEOFlow REST API 路由（Laravel 默认挂载在 /api 前缀下，本文件内为 v1 子路径）。
 *
 * 中间件：api.request_id 注入/透传 X-Request-Id；api.auth 校验管理员 Bearer；
 * api.scope:* 校验 Sanctum abilities；新版监测中心使用独立前端凭证。
 * 幂等写操作在控制器内按 route_key 处理。
 *
 * @see bak/api/v1/index.php 遗留单入口对照
 */

use App\Http\Controllers\Api\V1\ArticleController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BrandDiagnosisController;
use App\Http\Controllers\Api\V1\BrandDiagnosisLookupController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CrebeeAgentController;
use App\Http\Controllers\Api\V1\JobController;
use App\Http\Controllers\Api\V1\MaterialController;
use App\Http\Controllers\Api\V1\McpArticlePublicationController;
use App\Http\Controllers\Api\V1\McpBrandDiagnosisController;
use App\Http\Controllers\Api\V1\McpVideoGenerationController;
use App\Http\Controllers\Api\V1\MediaResourceController;
use App\Http\Controllers\Api\V1\MediaSubmissionController;
use App\Http\Controllers\Api\V1\MonitorAuthController;
use App\Http\Controllers\Api\V1\MonitorBrandDiagnosisController;
use App\Http\Controllers\Api\V1\MonitorBrandMonitoringController;
use App\Http\Controllers\Api\V1\MonitoringDashboardController;
use App\Http\Controllers\Api\V1\MonitoringReportPdfController;
use App\Http\Controllers\Api\V1\MonitorMediaPublishingController;
use App\Http\Controllers\Api\V1\MonitorOpenPlatformApplicationController;
use App\Http\Controllers\Api\V1\MonitorWebsiteContentController;
use App\Http\Controllers\Api\V1\MonitorWebsiteController;
use App\Http\Controllers\Api\V1\OpenPlatformAuthController;
use App\Http\Controllers\Api\V1\OpenPlatformDataController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Middleware\AuthenticateMonitorUser;
use Illuminate\Support\Facades\Route;

// 实际路径形如：/api/v1/...
Route::prefix('v1')
    ->middleware(['api.request_id'])
    ->group(function (): void {
        // 公开：管理员登录，返回 API Token（无需 Bearer）
        Route::post('auth/login', [AuthController::class, 'login']);
        Route::post('monitor/auth/login', [MonitorAuthController::class, 'login'])
            ->middleware('throttle:machine-api');
        Route::post('monitor/auth/sso/exchange', [MonitorAuthController::class, 'exchangeSso'])
            ->middleware('throttle:machine-api');

        Route::middleware(['throttle:machine-api', AuthenticateMonitorUser::class])
            ->prefix('monitor')
            ->group(function (): void {
                Route::post('auth/logout', [MonitorAuthController::class, 'logout']);
                Route::get('website', [MonitorWebsiteController::class, 'index']);
                Route::put('website', [MonitorWebsiteController::class, 'update']);
                Route::get('website/content', [MonitorWebsiteContentController::class, 'index']);
                Route::post('website/categories', [MonitorWebsiteContentController::class, 'storeCategory']);
                Route::put('website/categories/{category}', [MonitorWebsiteContentController::class, 'updateCategory'])
                    ->whereNumber('category');
                Route::delete('website/categories/{category}', [MonitorWebsiteContentController::class, 'destroyCategory'])
                    ->whereNumber('category');
                Route::post('website/articles/cover-image', [MonitorWebsiteContentController::class, 'uploadArticleCover']);
                Route::post('website/articles/images', [MonitorWebsiteContentController::class, 'uploadArticleImage']);
                Route::post('website/articles', [MonitorWebsiteContentController::class, 'storeArticle']);
                Route::get('website/articles/{article}', [MonitorWebsiteContentController::class, 'showArticle'])
                    ->whereNumber('article');
                Route::put('website/articles/{article}', [MonitorWebsiteContentController::class, 'updateArticle'])
                    ->whereNumber('article');
                Route::delete('website/articles/{article}', [MonitorWebsiteContentController::class, 'destroyArticle'])
                    ->whereNumber('article');
                Route::get('dashboard', [MonitoringDashboardController::class, 'index']);
                Route::get('report/pdf', [MonitoringReportPdfController::class, 'show']);
                Route::get('brand-diagnosis', [MonitorBrandDiagnosisController::class, 'index']);
                Route::get('brand-diagnosis/options', [MonitorBrandDiagnosisController::class, 'options']);
                Route::post('brand-diagnosis', [MonitorBrandDiagnosisController::class, 'store'])
                    ->middleware('throttle:mcp-paid-write');
                Route::get('brand-diagnosis/{run}', [MonitorBrandDiagnosisController::class, 'show'])
                    ->whereNumber('run');
                Route::post('brand-diagnosis/{run}/confirm', [MonitorBrandDiagnosisController::class, 'confirm'])
                    ->whereNumber('run')
                    ->middleware('throttle:mcp-paid-write');
                Route::get('brand-monitoring', [MonitorBrandMonitoringController::class, 'index']);
                Route::post('brand-monitoring/suggestions', [MonitorBrandMonitoringController::class, 'suggestions'])
                    ->middleware('throttle:6,1');
                Route::post('brand-monitoring', [MonitorBrandMonitoringController::class, 'store'])
                    ->middleware('throttle:mcp-paid-write');
                Route::get('brand-monitoring/{plan}', [MonitorBrandMonitoringController::class, 'show'])
                    ->whereNumber('plan');
                Route::put('brand-monitoring/{plan}', [MonitorBrandMonitoringController::class, 'update'])
                    ->whereNumber('plan');
                Route::delete('brand-monitoring/{plan}', [MonitorBrandMonitoringController::class, 'destroy'])
                    ->whereNumber('plan');
                Route::post('brand-monitoring/{plan}/pause', [MonitorBrandMonitoringController::class, 'pause'])
                    ->whereNumber('plan');
                Route::post('brand-monitoring/{plan}/resume', [MonitorBrandMonitoringController::class, 'resume'])
                    ->whereNumber('plan');
                Route::post('brand-monitoring/{plan}/duplicate', [MonitorBrandMonitoringController::class, 'duplicate'])
                    ->whereNumber('plan');
                Route::post('brand-monitoring/{plan}/run', [MonitorBrandMonitoringController::class, 'runNow'])
                    ->whereNumber('plan')
                    ->middleware('throttle:mcp-paid-write');
                Route::get('open-platform/apps', [MonitorOpenPlatformApplicationController::class, 'index']);
                Route::post('open-platform/apps', [MonitorOpenPlatformApplicationController::class, 'store']);
                Route::patch('open-platform/apps/{application}', [MonitorOpenPlatformApplicationController::class, 'update'])
                    ->whereNumber('application');
                Route::post('open-platform/apps/{application}/rotate-secret', [MonitorOpenPlatformApplicationController::class, 'rotateSecret'])
                    ->whereNumber('application');
                Route::delete('open-platform/apps/{application}', [MonitorOpenPlatformApplicationController::class, 'destroy'])
                    ->whereNumber('application');
                Route::get('media/resources', [MonitorMediaPublishingController::class, 'resources']);
                Route::get('media/articles', [MonitorMediaPublishingController::class, 'articles']);
                Route::get('media/credits', [MonitorMediaPublishingController::class, 'credits']);
                Route::get('media/submissions', [MonitorMediaPublishingController::class, 'submissions']);
                Route::post('media/submissions', [MonitorMediaPublishingController::class, 'store'])
                    ->middleware('throttle:mcp-paid-write');
                Route::post('media/submissions/{submission}/sync', [MonitorMediaPublishingController::class, 'sync'])
                    ->whereNumber('submission');
                Route::post('media/submissions/{submission}/cancel', [MonitorMediaPublishingController::class, 'cancel'])
                    ->whereNumber('submission');
                Route::post('media/submissions/{submission}/appeal', [MonitorMediaPublishingController::class, 'appeal'])
                    ->whereNumber('submission');
            });

        Route::post('open-platform/auth/token', [OpenPlatformAuthController::class, 'token'])
            ->middleware('throttle:12,1');

        Route::prefix('open-platform')
            ->middleware(['throttle:machine-api', 'open-platform.auth'])
            ->group(function (): void {
                Route::get('report', [OpenPlatformDataController::class, 'report'])
                    ->middleware('open-platform.scope:reports:read');
                Route::get('diagnosis-records', [OpenPlatformDataController::class, 'diagnosisRecords'])
                    ->middleware('open-platform.scope:diagnosis-records:read');
                Route::get('platforms', [OpenPlatformDataController::class, 'platforms'])
                    ->middleware('open-platform.scope:platforms:read');
                Route::get('questions', [OpenPlatformDataController::class, 'questions'])
                    ->middleware('open-platform.scope:questions:read');
                Route::get('mentions', [OpenPlatformDataController::class, 'mentions'])
                    ->middleware('open-platform.scope:mentions:read');
                Route::get('sentiment', [OpenPlatformDataController::class, 'sentiment'])
                    ->middleware('open-platform.scope:sentiment:read');
                Route::get('sources', [OpenPlatformDataController::class, 'sources'])
                    ->middleware('open-platform.scope:sources:read');
                Route::get('conversations', [OpenPlatformDataController::class, 'conversations'])
                    ->middleware('open-platform.scope:conversations:read');
                Route::get('citations', [OpenPlatformDataController::class, 'citations'])
                    ->middleware('open-platform.scope:citations:read');
                Route::get('media-submissions', [OpenPlatformDataController::class, 'mediaSubmissions'])
                    ->middleware('open-platform.scope:media-submissions:read');
            });

        Route::middleware(['throttle:machine-api', 'brand-diagnosis.api-key'])->group(function (): void {
            Route::post('brand-diagnoses', [BrandDiagnosisController::class, 'store']);
        });

        Route::middleware(['brand-diagnosis.lookup-api-key'])->group(function (): void {
            Route::get('brand-diagnoses/search', [BrandDiagnosisLookupController::class, 'search']);
            Route::get('brand-diagnoses/search/status/{lookupId}', [BrandDiagnosisLookupController::class, 'status'])
                ->where('lookupId', '[A-Za-z0-9_]+');
        });

        Route::middleware(['throttle:machine-api', 'brand-diagnosis.api-key'])->group(function (): void {
            Route::get('brand-diagnoses/{taskKey}', [BrandDiagnosisController::class, 'show']);
        });

        // 需有效 Token + 对应 scope
        Route::middleware(['throttle:machine-api', 'api.auth', 'throttle:api-token'])->group(function (): void {
            // 机器凭证自检：独立 GEO MCP 服务使用，不要求额外业务 scope
            Route::get('auth/me', [AuthController::class, 'me'])->middleware('api.scope:mcp:connect');

            // MCP 品牌诊断：必须同时具备专用连接权限，并按读写 scope 动态开放工具
            Route::prefix('mcp/brand-diagnoses')->middleware('api.scope:mcp:connect')->group(function (): void {
                Route::get('/', [McpBrandDiagnosisController::class, 'index'])
                    ->middleware('api.scope:brand-diagnoses:read');
                Route::post('/', [McpBrandDiagnosisController::class, 'store'])
                    ->middleware('api.scope:brand-diagnoses:write');
                Route::get('{run}', [McpBrandDiagnosisController::class, 'show'])
                    ->whereNumber('run')
                    ->middleware('api.scope:brand-diagnoses:read');
                Route::post('{run}/confirm', [McpBrandDiagnosisController::class, 'confirm'])
                    ->whereNumber('run')
                    ->middleware('api.scope:brand-diagnoses:write');
            });

            // MCP 专用业务接口：必须具备专用连接权限，并按独立 scope 动态开放工具
            Route::prefix('mcp')->middleware('api.scope:mcp:connect')->group(function (): void {
                Route::post('articles/{article}/publish', [McpArticlePublicationController::class, 'publish'])
                    ->whereNumber('article')
                    ->middleware('api.scope:articles:site-publish');
                Route::get('videos', [McpVideoGenerationController::class, 'index'])
                    ->middleware('api.scope:videos:read');
                Route::post('videos', [McpVideoGenerationController::class, 'store'])
                    ->middleware(['api.scope:videos:write', 'throttle:mcp-paid-write']);
                Route::get('videos/{video}', [McpVideoGenerationController::class, 'show'])
                    ->whereNumber('video')
                    ->middleware('api.scope:videos:read');
            });

            // catalog:read — 下拉元数据（模型、提示词、库、作者、分类等）
            Route::get('catalog', [CatalogController::class, 'show'])->middleware('api.scope:catalog:read');

            // tasks:* — 任务 CRUD、启停、入队、子 Job 列表
            Route::get('tasks', [TaskController::class, 'index'])->middleware('api.scope:tasks:read');
            Route::post('tasks', [TaskController::class, 'store'])->middleware('api.scope:tasks:write');
            Route::get('tasks/{task}', [TaskController::class, 'show'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:read');
            Route::patch('tasks/{task}', [TaskController::class, 'update'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:write');
            Route::delete('tasks/{task}', [TaskController::class, 'destroy'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:write');
            Route::post('tasks/{task}/start', [TaskController::class, 'start'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:write');
            Route::post('tasks/{task}/stop', [TaskController::class, 'stop'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:write');
            Route::post('tasks/{task}/enqueue', [TaskController::class, 'enqueue'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:write');
            Route::get('tasks/{task}/jobs', [TaskController::class, 'jobs'])
                ->whereNumber('task')
                ->middleware('api.scope:tasks:read');

            // jobs:read — 单条 task_runs 执行记录
            Route::get('jobs/{job}', [JobController::class, 'show'])
                ->whereNumber('job')
                ->middleware('api.scope:jobs:read');

            // materials:* — 后台素材库 CRUD 与库内条目管理
            Route::get('materials', [MaterialController::class, 'summary'])->middleware('api.scope:materials:read');
            Route::get('materials/{type}', [MaterialController::class, 'index'])->middleware('api.scope:materials:read');
            Route::post('materials/{type}', [MaterialController::class, 'store'])->middleware('api.scope:materials:write');
            Route::get('materials/{type}/{id}', [MaterialController::class, 'show'])
                ->whereNumber('id')
                ->middleware('api.scope:materials:read');
            Route::patch('materials/{type}/{id}', [MaterialController::class, 'update'])
                ->whereNumber('id')
                ->middleware('api.scope:materials:write');
            Route::delete('materials/{type}/{id}', [MaterialController::class, 'destroy'])
                ->whereNumber('id')
                ->middleware('api.scope:materials:write');
            Route::get('materials/{type}/{id}/items', [MaterialController::class, 'items'])
                ->whereNumber('id')
                ->middleware('api.scope:materials:read');
            Route::post('materials/{type}/{id}/items', [MaterialController::class, 'storeItem'])
                ->whereNumber('id')
                ->middleware('api.scope:materials:write');
            Route::delete('materials/{type}/{id}/items', [MaterialController::class, 'destroyItems'])
                ->whereNumber('id')
                ->middleware('api.scope:materials:write');

            // articles:* — 文章 CRUD、审核、发布、软删
            Route::get('articles', [ArticleController::class, 'index'])->middleware('api.scope:articles:read');
            Route::post('articles', [ArticleController::class, 'store'])->middleware('api.scope:articles:write');
            Route::get('articles/{article}', [ArticleController::class, 'show'])
                ->whereNumber('article')
                ->middleware('api.scope:articles:read');
            Route::patch('articles/{article}', [ArticleController::class, 'update'])
                ->whereNumber('article')
                ->middleware('api.scope:articles:write');
            Route::post('articles/{article}/review', [ArticleController::class, 'review'])
                ->whereNumber('article')
                ->middleware('api.scope:articles:publish');
            Route::post('articles/{article}/publish', [ArticleController::class, 'publish'])
                ->whereNumber('article')
                ->middleware('api.scope:articles:publish');
            Route::post('articles/{article}/trash', [ArticleController::class, 'trash'])
                ->whereNumber('article')
                ->middleware('api.scope:articles:write');

            Route::get('media/resources', [MediaResourceController::class, 'index'])->middleware('api.scope:media:read');
            Route::get('media/resources/{resource}', [MediaResourceController::class, 'show'])
                ->whereNumber('resource')
                ->middleware('api.scope:media:read');
            Route::get('media/submissions', [MediaSubmissionController::class, 'index'])->middleware('api.scope:media:read');
            Route::post('media/submissions', [MediaSubmissionController::class, 'store'])
                ->middleware(['api.scope:media:submit', 'throttle:mcp-paid-write']);
            Route::get('media/submissions/{submission}', [MediaSubmissionController::class, 'show'])
                ->whereNumber('submission')
                ->middleware('api.scope:media:read');
            Route::post('media/submissions/{submission}/sync', [MediaSubmissionController::class, 'sync'])
                ->whereNumber('submission')
                ->middleware('api.scope:media:sync');
            Route::post('media/submissions/{submission}/cancel', [MediaSubmissionController::class, 'cancel'])
                ->whereNumber('submission')
                ->middleware('api.scope:media:sync');
            Route::post('media/submissions/{submission}/appeal', [MediaSubmissionController::class, 'appeal'])
                ->whereNumber('submission')
                ->middleware('api.scope:media:sync');
        });

        Route::prefix('crebee-agent')
            ->middleware(['crebee.agent'])
            ->group(function (): void {
                Route::post('heartbeat', [CrebeeAgentController::class, 'heartbeat']);
                Route::post('accounts/sync', [CrebeeAgentController::class, 'syncAccounts']);
                Route::get('jobs/next', [CrebeeAgentController::class, 'nextJob']);
                Route::post('jobs/{job}/accepted', [CrebeeAgentController::class, 'accepted'])
                    ->whereNumber('job');
                Route::post('jobs/{job}/events', [CrebeeAgentController::class, 'events'])
                    ->whereNumber('job');
                Route::post('jobs/{job}/finished', [CrebeeAgentController::class, 'finished'])
                    ->whereNumber('job');
                Route::post('jobs/{job}/failed', [CrebeeAgentController::class, 'failed'])
                    ->whereNumber('job');
            });
    });
