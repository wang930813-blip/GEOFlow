<?php

/**
 * Created by Codex.
 * @Date: 2026-11-30
 * @Time: 11:19:03
 * @UpdateTime: 2026-12-01 12:14:25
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
    /**
     * @Name: track
     * @Description: 按正式发布地址匹配已确认的引用，记录每条命中的引用链接，同一回答中同篇文章只计一次。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:19:03
     * @UpdateTime: 2026-12-01 12:14:25
     * @Param: BrandDiagnosisRun $run 当前已授权的诊断
     * @Param: Site|null $site 当前诊断站点
     * @Param: int $ownerAdminId 当前账号
     * @Param: Collection<int,BrandDiagnosisResult> $results 已筛选的回答
     * @Param: Collection<int,BrandDiagnosisQuestion> $questions 已筛选的问题
     * @Return: array{items:list<array<string,mixed>>,summary:array<string,int>,owned_source_urls:array<int,array<string,true>>} 作品引用、统计与每条回答的自发作品链接
     * @Throws: 无
     */
    public function track(
        BrandDiagnosisRun $run,
        ?Site $site,
        int $ownerAdminId,
        Collection $results,
        Collection $questions
    ): array {
        $items = [];
        $candidates = [];
        $ownedSourceUrls = [];
        $siteId = (int) $run->site_id;
        $runOwnerId = (int) $run->owner_admin_id;
        $ownerAdminId = $ownerAdminId ?: $runOwnerId;
        if ($siteId <= 0 || $ownerAdminId <= 0 || ($runOwnerId > 0 && $runOwnerId !== $ownerAdminId)) {
            return [
                'items' => [],
                'summary' => ['citation_count' => 0, 'article_count' => 0, 'platform_count' => 0],
                'owned_source_urls' => [],
            ];
        }

        foreach ($results->where('status', 'success') as $result) {
            $answer = (string) $result->answer;
            preg_match_all('/\[(?:ref_)?([1-9]\d*)\]/iu', $answer, $markers);
            preg_match_all('~https?://[^\s<>()\[\]{}\x22\x27，。；！？、]+~iu', $answer, $links);
            $answerUrls = array_map($this->urlKey(...), $links[0]);

            foreach ($result->sources as $source) {
                $url = trim((string) $source->url);
                $key = $this->urlKey($url);
                if ($key === null) {
                    continue;
                }

                // 检索候选须有该条回答的引用编号或链接佐证，显式引用直接使用。
                $index = (string) data_get($source->meta, 'index', '');
                $type = (string) $source->source_type;
                if (! in_array($type, ['url_citation', 'citation'], true)
                    && ! in_array($index, $markers[1], true)
                    && ! in_array($key, $answerUrls, true)) {
                    continue;
                }

                $candidates[$key][] = ['result' => $result, 'url' => $url, 'index' => $index];
            }
        }

        $works = $candidates === [] ? [] : $this->publishedWorks($site, $siteId, $ownerAdminId, $candidates);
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
                    'run_id' => (int) $run->id,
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
        $rows = collect($items)
            ->sortByDesc('time')
            ->values()
            ->map(static fn (array $item): array => [
                ...$item,
                'article_citation_count' => $articleCounts->get($item['article_id']),
            ]);

        return [
            'items' => $rows->all(),
            'owned_source_urls' => $ownedSourceUrls,
            'summary' => [
                'citation_count' => $rows->count(),
                'article_count' => $articleCounts->count(),
                'platform_count' => $rows->pluck('platform')->unique()->count(),
            ],
        ];
    }

    /**
     * @Name: publishedWorks
     * @Description: 读取当前站点和账号的媒资发布链接、分发链接和自有官网文章地址。
     * @Author: cdkay
     * @CreateTime: 2026-11-30 11:19:03
     * @UpdateTime: 2026-11-30 11:19:03
     * @Param: Site|null $site 当前站点及绑定域名
     * @Param: int $siteId 站点编号
     * @Param: int $ownerAdminId 账号编号
     * @Param: array<string,mixed> $candidates 带有引用证据的网页
     * @Return: array<string,array<int,array<string,mixed>>> 候选地址与已发布作品的对应关系
     * @Throws: 无
     */
    private function publishedWorks(?Site $site, int $siteId, int $ownerAdminId, array $candidates): array
    {
        $works = [];
        $remember = function (string $url, int $articleId, string $title, string $category) use ($candidates, &$works): void {
            $key = $this->urlKey($url);
            if ($key !== null && isset($candidates[$key])) {
                $works[$key][$articleId] ??= [
                    'article_id' => $articleId,
                    'title' => $title,
                    'category' => $category,
                    'publication_url' => $url,
                ];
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
        if ($origins === []) {
            return $works;
        }

        // 只查询候选 URL 对应的官网文章别名，避免遍历整个文章库。
        $slugs = [];
        foreach (array_keys($candidates) as $key) {
            if (preg_match('~^[^/]+/article/([^/?]+)$~D', $key, $parts) === 1) {
                $slugs[] = rawurldecode($parts[1]);
            }
        }
        foreach (array_chunk(array_unique($slugs), 200) as $chunk) {
            $articles = (clone $ownedArticles)->published()->whereIn('slug', $chunk)->get(['id', 'slug', 'title']);
            foreach ($articles as $article) {
                foreach ($origins as $origin) {
                    $remember($origin.'/article/'.rawurlencode((string) $article->slug), (int) $article->id, (string) $article->title, '自有官网');
                }
            }
        }

        return $works;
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
