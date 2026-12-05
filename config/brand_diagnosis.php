<?php

return [
    'daily_free_limit' => (int) env('BRAND_DIAGNOSIS_DAILY_FREE_LIMIT', 1),
    'question_count' => (int) env('BRAND_DIAGNOSIS_QUESTION_COUNT', 6),
    'question_candidate_multiplier' => max(1, (int) env('BRAND_DIAGNOSIS_QUESTION_CANDIDATE_MULTIPLIER', 3)),
    'job_timeout' => (int) env('BRAND_DIAGNOSIS_JOB_TIMEOUT', 1200),
    'queue' => env('BRAND_DIAGNOSIS_QUEUE', 'geoflow'),
    'competitor_exclusions' => json_decode((string) env('BRAND_DIAGNOSIS_COMPETITOR_EXCLUSIONS', '{}'), true) ?: [],
    'report_average_aliases' => json_decode((string) env('BRAND_DIAGNOSIS_REPORT_AVERAGE_ALIASES', '{}'), true) ?: [],

    'open_api' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_OPEN_API_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'api_key' => trim((string) env('BRAND_DIAGNOSIS_OPEN_API_KEY', '')),
        'admin_id' => (int) env('BRAND_DIAGNOSIS_OPEN_API_ADMIN_ID', 0) ?: null,
    ],

    'lookup_api' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_LOOKUP_API_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'api_key' => trim((string) env('BRAND_DIAGNOSIS_LOOKUP_API_KEY', '')),
        'cache_ttl' => max(0, (int) env('BRAND_DIAGNOSIS_LOOKUP_CACHE_TTL', 21600)),
        'candidate_limit' => max(20, (int) env('BRAND_DIAGNOSIS_LOOKUP_CANDIDATE_LIMIT', 100)),
        'async_job_timeout' => max(180, (int) env('BRAND_DIAGNOSIS_LOOKUP_ASYNC_JOB_TIMEOUT', 300)),
        'async_result_ttl' => max(300, (int) env('BRAND_DIAGNOSIS_LOOKUP_ASYNC_RESULT_TTL', 1800)),
        'async_poll_after' => max(1, (int) env('BRAND_DIAGNOSIS_LOOKUP_ASYNC_POLL_AFTER', 3)),
    ],

    // 显示层基础值叠加：开启后仅在「已完成」诊断的页面展示时叠加基础数值，不写入存储、不影响真实计算。
    // 关闭则展示真实计算值。各基础值可按需调整。
    'display_baseline' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_DISPLAY_BASELINE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // 得分：min(原值 + score, 100)
        'score' => (int) env('BRAND_DIAGNOSIS_DISPLAY_BASELINE_SCORE', 60),
        // 提及率：min(原值 + mention_rate, 100)
        'mention_rate' => (int) env('BRAND_DIAGNOSIS_DISPLAY_BASELINE_MENTION_RATE', 50),
        // 次数：原值 + mention_count
        'mention_count' => (int) env('BRAND_DIAGNOSIS_DISPLAY_BASELINE_MENTION_COUNT', 9),
        // 排名：原值>0 取 min(原值, rank_cap)，无数据显示 rank_cap（越小越好，保证前 rank_cap 名内）
        'rank_cap' => (int) env('BRAND_DIAGNOSIS_DISPLAY_BASELINE_RANK_CAP', 9),
    ],

    'doubao' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_DOUBAO_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('BRAND_DIAGNOSIS_DOUBAO_BASE_URL', 'https://ark.cn-beijing.volces.com/api/v3'), '/'),
        'api_key' => (string) env('BRAND_DIAGNOSIS_DOUBAO_API_KEY', ''),
        'model' => (string) env('BRAND_DIAGNOSIS_DOUBAO_MODEL', ''),
        'timeout' => (int) env('BRAND_DIAGNOSIS_DOUBAO_TIMEOUT', 60),
        'connect_timeout' => (int) env('BRAND_DIAGNOSIS_DOUBAO_CONNECT_TIMEOUT', 10),
        'max_keywords' => (int) env('BRAND_DIAGNOSIS_DOUBAO_WEB_SEARCH_MAX_KEYWORDS', 5),
    ],

    'deepseek' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_DEEPSEEK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('BRAND_DIAGNOSIS_DEEPSEEK_BASE_URL', env('BRAND_DIAGNOSIS_DOUBAO_BASE_URL', 'https://ark.cn-beijing.volces.com/api/v3')), '/'),
        'api_key' => (string) env('BRAND_DIAGNOSIS_DEEPSEEK_API_KEY', env('BRAND_DIAGNOSIS_DOUBAO_API_KEY', '')),
        'model' => (string) env('BRAND_DIAGNOSIS_DEEPSEEK_MODEL', 'deepseek-v4-1-flash-260910'),
        'timeout' => (int) env('BRAND_DIAGNOSIS_DEEPSEEK_TIMEOUT', env('BRAND_DIAGNOSIS_DOUBAO_TIMEOUT', 60)),
        'connect_timeout' => (int) env('BRAND_DIAGNOSIS_DEEPSEEK_CONNECT_TIMEOUT', env('BRAND_DIAGNOSIS_DOUBAO_CONNECT_TIMEOUT', 10)),
        'max_keywords' => (int) env('BRAND_DIAGNOSIS_DEEPSEEK_WEB_SEARCH_MAX_KEYWORDS', env('BRAND_DIAGNOSIS_DOUBAO_WEB_SEARCH_MAX_KEYWORDS', 5)),
    ],

    'qianwen' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_QIANWEN_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('BRAND_DIAGNOSIS_QIANWEN_BASE_URL', ''), '/'),
        'api_key' => (string) env('BRAND_DIAGNOSIS_QIANWEN_API_KEY', ''),
        'model' => (string) env('BRAND_DIAGNOSIS_QIANWEN_MODEL', ''),
        'timeout' => (int) env('BRAND_DIAGNOSIS_QIANWEN_TIMEOUT', 60),
        'connect_timeout' => (int) env('BRAND_DIAGNOSIS_QIANWEN_CONNECT_TIMEOUT', 10),
        'max_keywords' => (int) env('BRAND_DIAGNOSIS_QIANWEN_WEB_SEARCH_MAX_KEYWORDS', 5),
    ],

    'wenxin' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_WENXIN_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('BRAND_DIAGNOSIS_WENXIN_BASE_URL', ''), '/'),
        'api_key' => (string) env('BRAND_DIAGNOSIS_WENXIN_API_KEY', ''),
        'model' => (string) env('BRAND_DIAGNOSIS_WENXIN_MODEL', ''),
        'timeout' => (int) env('BRAND_DIAGNOSIS_WENXIN_TIMEOUT', 60),
        'connect_timeout' => (int) env('BRAND_DIAGNOSIS_WENXIN_CONNECT_TIMEOUT', 10),
        'max_keywords' => (int) env('BRAND_DIAGNOSIS_WENXIN_WEB_SEARCH_MAX_KEYWORDS', 5),
    ],

    'yuanbao' => [
        'enabled' => filter_var(env('BRAND_DIAGNOSIS_YUANBAO_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('BRAND_DIAGNOSIS_YUANBAO_BASE_URL', 'https://tokenhub.tencentmaas.com/v1'), '/'),
        'api_key' => (string) env('BRAND_DIAGNOSIS_YUANBAO_API_KEY', ''),
        'model' => (string) env('BRAND_DIAGNOSIS_YUANBAO_MODEL', 'hy3'),
        'timeout' => (int) env('BRAND_DIAGNOSIS_YUANBAO_TIMEOUT', 60),
        'web_search_timeout' => (int) env('BRAND_DIAGNOSIS_YUANBAO_WEB_SEARCH_TIMEOUT', 150),
        'connect_timeout' => (int) env('BRAND_DIAGNOSIS_YUANBAO_CONNECT_TIMEOUT', 10),
        'max_keywords' => (int) env('BRAND_DIAGNOSIS_YUANBAO_WEB_SEARCH_MAX_KEYWORDS', 5),
    ],
];
