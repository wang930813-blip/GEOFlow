<?php

/**
 * Created by Codex.
 * @Date: 2026-11-30
 * @Time: 11:19:03
 * @UpdateTime: 2026-12-01 15:05:25
 * @Author: cdkay
 * @Email: network@iyuanma.net
 *
 * @File： WorkCitationTrackingService.php
 * @Description: 将已确认的诊断引用归因到当前账号发布的具体文章。
 */

namespace App\Services\MonitoringCenter;

use App\Models\Article;
use App\Models\ArticleDistribution;
use App\Models\BrandDiagnosisQuestion;
use App\Models\BrandDiagnosisResult;
use App\Models\BrandDiagnosisRun;
use App\Models\MediaSubmission;
use App\Models\Site;
use App\Services\BrandDiagnosis\BrandDiagnosisPlatform;
use Illuminate\Support\Collection;

final class WorkCitationTrackingService
{
    public const PER_PAGE = 20;

    /**
     * @Name: track
     * @Description: 汇总当前账号已发布作品及其确认引用，补齐零引用作品并按需分页。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:19:03
     * @UpdateTime: 2026-12-01 14:33:05
     * @Param: BrandDiagnosisRun|null $run 当前已授权的诊断
     * @Param: Site|null $site 当前诊断站点
     * @Param: int $ownerAdminId 当前账号
     * @Param: Collection<int,BrandDiagnosisResult> $results 已筛选的回答
     * @Param: Collection<int,BrandDiagnosisQuestion> $questions 已筛选的问题
     * @Param: array{page?:int,per_page?:int,search?:string} $options 列表分页和搜索条件
     * @Return: array{items:list<array<string,mixed>>,summary:array<string,int>,owned_source_urls:array<int,array<string,true>>,pagination:array<string,int>|null} 作品引用、统计、自发作品标记和分页
     * @Throws: 无
     */
    public function track(
        ?BrandDiagnosisRun $run,
        ?Site $site,
        int $ownerAdminId,
        Collection $results,
        Collection $questions,
        array $options = []
    ): array {
        $items = [];
        $candidates = [];
        $ownedSourceUrls = [];
        $siteId = (int) ($run?->site_id ?? $site?->id);
        $runOwnerId = (int) $run?->owner_admin_id;
        $ownerAdminId = $ownerAdminId ?: $runOwnerId;
        if ($siteId <= 0 || $ownerAdminId <= 0 || ($runOwnerId > 0 && $runOwnerId !== $ownerAdminId)) {
            return [
                'items' => [],
                'summary' => ['citation_count' => 0, 'article_count' => 0, 'platform_count' => 0, 'published_article_count' => 0],
                'owned_source_urls' => [],
                'pagination' => $this->pagination($options, 0),
            ];
        }

        foreach ($results->where('status', 'success') as $result) {
            foreach ($this->confirmedSources($result) as $source) {
                $candidates[$source['key']][] = ['result' => $result, 'url' => $source['url'], 'index' => $source['index']];
            }
        }

        [$works, $published] = $this->publishedWorks($site, $siteId, $ownerAdminId, $candidates);
        $questionsById = $questions->keyBy('id');
        foreach ($candidates as $key => $matches) {
            // 一个链接关联多个不同作品时无法判定归属。
            if (count($works[$key] ?? []) !== 1) {
                continue;
            }

            $work = reset($works[$key]);
            foreach ($matches as $match) {
                $result = $match['result'];
                $articleId = $work['article_id'];
                $resultId = (int) $result->id;
                $questionId = (int) $result->question_id;
                // 同篇作品可以命中多条来源链接，链接标记独立于作品追踪去重。
                $ownedSourceUrls[$resultId][$match['url']] = true;
                $items[$resultId.':'.$articleId] ??= [
                    ...$work,
                    'run_id' => (int) $run?->id,
                    'question_id' => $questionId,
                    'result_id' => $resultId,
                    'question' => (string) ($questionsById->get($questionId)?->question ?? ''),
                    'answer' => (string) $result->answer,
                    'platform' => BrandDiagnosisPlatform::label((string) $result->platform),
                    'platform_key' => (string) $result->platform,
                    'url' => $match['url'],
                    'domain' => (string) parse_url($match['url'], PHP_URL_HOST),
                    'citation_index' => $match['index'] !== '' ? (int) $match['index'] : null,
                    'time' => ($result->checked_at ?? $result->created_at)?->format('Y-m-d H:i:s') ?? '',
                ];
            }
        }

        $articleCounts = collect($items)->countBy('article_id');
        $citedRows = collect($items)
            ->sortByDesc('time')
            ->values()
            ->map(static fn (array $item): array => [
                ...$item,
                'article_citation_count' => $articleCounts->get($item['article_id']),
            ]);
        // 保留逐条问答证据，为每篇没有确认引用的作品补一条零引用记录。
        $uncitedRows = collect($published)->diffKeys($articleCounts)->sortKeysDesc()
            ->map(static fn (array $work): array => [
                ...$work,
                'run_id' => $run?->id,
                'question_id' => null,
                'result_id' => null,
                'question' => null,
                'answer' => null,
                'platform' => null,
                'platform_key' => null,
                'url' => null,
                'domain' => null,
                'citation_index' => null,
                'time' => null,
                'article_citation_count' => 0,
            ]);
        $search = trim($options['search'] ?? '');
        $rows = $citedRows->concat($uncitedRows)
            ->when($search !== '', fn (Collection $rows): Collection => $rows
                ->filter(static fn (array $row): bool => mb_stripos(implode(' ', [
                    $row['title'], $row['category'], $row['platform'], $row['question'],
                    $row['domain'], $row['url'], $row['publication_url'],
                ]), $search, 0, 'UTF-8') !== false));
        $pagination = $this->pagination($options, $rows->count());

        return [
            'items' => ($pagination === null ? $rows : $rows->forPage($pagination['page'], $pagination['per_page']))
                ->values()->all(),
            'owned_source_urls' => $ownedSourceUrls,
            'summary' => [
                'citation_count' => $citedRows->count(),
                'article_count' => $articleCounts->count(),
                'platform_count' => $citedRows->pluck('platform')->unique()->count(),
                'published_article_count' => count($published),
            ],
            'pagination' => $pagination,
        ];
    }

    /**
     * @Name: confirmedSources
     * @Description: 提取单条回答中已确认的引用，保留链接、域名和引用编号。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 14:33:05
     * @UpdateTime: 2026-12-01 15:05:25
     * @Param: BrandDiagnosisResult $result 已预载来源的成功回答
     * @Return: list<array{key:string,url:string,domain:string,index:string}> 已确认引用的来源及链接归一化键
     * @Throws: 无
     */
    public function confirmedSources(BrandDiagnosisResult $result): array
    {
        if ($result->sources->isEmpty()) {
            return [];
        }

        $answer = (string) $result->answer;
        preg_match_all('/\[(?:ref_)?([1-9]\d*)\]/iu', $answer, $markers);
        preg_match_all('~https?://[^\s<>()\[\]{}\x22\x27，。；！？、]+~iu', $answer, $links);
        $answerUrls = array_map($this->urlKey(...), $links[0]);
        $confirmed = [];

        foreach ($result->sources as $source) {
            $url = trim((string) $source->url);
            $key = $this->urlKey($url);
            if ($key === null) {
                continue;
            }

            // 检索候选须有该条回答的引用编号或链接佐证，显式引用直接使用。
            $index = (string) data_get($source->meta, 'index', '');
            $type = (string) $source->source_type;
            if (in_array($type, ['url_citation', 'citation'], true)
                || in_array($index, $markers[1], true)
                || in_array($key, $answerUrls, true)) {
                $confirmed[] = [
                    'key' => $key,
                    'url' => $url,
                    'domain' => (string) $source->domain,
                    'index' => $index,
                ];
            }
        }

        return $confirmed;
    }

    /**
     * @Name: pagination
     * @Description: 按已校验的页码和每页数量计算作品列表分页信息。
     * @Author: cdkay
     * @CreateTime: 2026-12-01 12:32:43
     * @UpdateTime: 2026-12-01 12:32:43
     * @Param: array{page?:int,per_page?:int,search?:string} $options 列表条件
     * @Param: int $total 当前搜索结果的明细行总数
     * @Return: array<string,int>|null 分页信息或报告模式下的空值
     * @Throws: 无
     */
    private function pagination(array $options, int $total): ?array
    {
        if (! isset($options['page'])) {
            return null;
        }

        $perPage = $options['per_page'] ?? self::PER_PAGE;

        return [
            'page' => $options['page'],
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * @Name: publishedWorks
     * @Description: 读取当前账号经官网、媒资和站点分发发布的作品及可匹配的引用地址。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:19:03
     * @UpdateTime: 2026-12-01 12:32:43
     * @Param: Site|null $site 当前站点及绑定域名
     * @Param: int $siteId 站点编号
     * @Param: int $ownerAdminId 账号编号
     * @Param: array<string,mixed> $candidates 带有引用证据的网页
     * @Return: array{array<string,array<int,array<string,mixed>>>,array<int,array<string,mixed>>} 候选链接匹配表及完整作品清单
     * @Throws: 无
     */
    private function publishedWorks(?Site $site, int $siteId, int $ownerAdminId, array $candidates): array
    {
        $works = [];
        $published = [];
        $remember = function (string $url, int $articleId, string $title, string $category) use ($candidates, &$works, &$published): void {
            $key = $this->urlKey($url);
            $work = [
                'article_id' => $articleId,
                'title' => $title,
                'category' => $category,
                'publication_url' => $key === null ? null : $url,
            ];
            if (! isset($published[$articleId]['publication_url'])) {
                $published[$articleId] = $work;
            }
            if ($key !== null && isset($candidates[$key])) {
                $works[$key][$articleId] ??= $work;
            }
        };

        $submissions = MediaSubmission::query()
            ->withoutGlobalScopes(['current_site', 'admin_owner'])
            ->where('site_id', $siteId)
            ->where('owner_admin_id', $ownerAdminId)
            ->where('status', 'published')
            ->where('published_url', '<>', '')
            ->select(['id', 'article_id', 'title_snapshot', 'published_url'])
            ->lazyById();
        foreach ($submissions as $submission) {
            $remember((string) $submission->published_url, (int) $submission->article_id, (string) $submission->title_snapshot, '媒资投稿');
        }

        $ownedArticles = Article::query()
            ->withoutGlobalScopes(['current_site', 'admin_owner'])
            ->where('site_id', $siteId)
            ->where('owner_admin_id', $ownerAdminId);
        $distributions = ArticleDistribution::query()
            ->withoutGlobalScope('current_site')
            ->where('site_id', $siteId)
            ->where('status', 'synced')
            ->where('action', '<>', 'delete')
            ->where('remote_url', '<>', '')
            ->whereIn('article_id', (clone $ownedArticles)->select('id'))
            ->with(['article' => fn ($query) => $query->withoutGlobalScopes(['current_site', 'admin_owner'])->select(['id', 'title'])])
            ->select(['id', 'article_id', 'remote_url'])
            ->lazyById();
        foreach ($distributions as $distribution) {
            if ($distribution->article instanceof Article) {
                $remember((string) $distribution->remote_url, (int) $distribution->article_id, (string) $distribution->article->title, '站点分发');
            }
        }

        $origins = [];
        if ($site instanceof Site && (int) $site->id === $siteId) {
            foreach ([$site->domain, $site->custom_domain] as $domain) {
                $domain = trim((string) $domain);
                if ($domain !== '') {
                    $origin = preg_match('~^https?://~i', $domain) ? $domain : 'https://'.$domain;
                    $origins[] = rtrim($origin, '/');
                }
            }
        }
        // 只读取已发布作品的列表字段，逐批读取以控制长文章库的内存开销。
        $articles = (clone $ownedArticles)->published()->select(['id', 'slug', 'title'])->lazyById();
        foreach ($articles as $article) {
            foreach ($origins ?: [null] as $origin) {
                $url = $origin === null || $article->slug === '' ? '' : $origin.'/article/'.rawurlencode((string) $article->slug);
                $remember($url, (int) $article->id, (string) $article->title, '自有官网');
            }
        }

        return [$works, $published];
    }

    /**
     * @Name: urlKey
     * @Description: 比对完整域名、路径和内容参数，忽略片段及常见渠道追踪参数。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:19:03
     * @UpdateTime: 2026-11-30 11:19:03
     * @Param: string $url 原始网页地址
     * @Return: string|null 地址比较键，无效地址返回空值
     * @Throws: 无
     */
    private function urlKey(string $url): ?string
    {
        $parts = parse_url(trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user'])
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        $port = $parts['port'] ?? null;
        $port = in_array($port, [null, 80, 443], true) ? '' : ':'.$port;
        $path = rtrim($parts['path'] ?? '/', '/') ?: '/';
        $path = implode('/', array_map(static fn (string $segment): string => rawurlencode(rawurldecode($segment)), explode('/', $path)));
        $parameters = array_filter(
            explode('&', $parts['query'] ?? ''),
            static fn (string $parameter): bool => $parameter !== '' && ! preg_match('/^(?:utm_[^=]*|fbclid|gclid)(?:=|$)/i', $parameter)
        );

        return $host.$port.$path.($parameters === [] ? '' : '?'.implode('&', $parameters));
    }
}
