<?php

namespace App\Services\Notices;

class NoticeParserService
{
    private const ALLOWED_CATEGORIES = [
        'jobs', 'results', 'admit-cards', 'answer-keys', 'syllabus',
        'admissions', 'certificate-verification', 'schemes', 'scholarships',
    ];

    /**
     * @param  array<string, mixed>|null  $config
     * @return list<array<string, mixed>>
     */
    public function parse(string $body, string $method, ?string $defaultCategory = 'jobs', ?string $defaultOrg = null, ?string $baseUrl = null, ?array $config = null): array
    {
        return match ($method) {
            'rss' => $this->parseRss($body, $defaultCategory, $defaultOrg),
            'api' => $this->parseJson($body, $defaultCategory, $defaultOrg),
            'html' => ($config['parser'] ?? null) === 'nta_notices'
                ? $this->parseNtaNotices($body, $defaultCategory, $defaultOrg, $baseUrl)
                : $this->parseHtml($body, $defaultCategory, $defaultOrg, $baseUrl),
            default => [],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseRss(string $xmlBody, ?string $defaultCategory, ?string $defaultOrg): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlBody, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            return [];
        }
        $items = [];
        $nodes = $xml->channel->item ?? $xml->entry ?? [];
        foreach ($nodes as $node) {
            $title = trim(strip_tags((string) ($node->title ?? '')));
            $link = trim((string) ($node->link['href'] ?? $node->link ?? ''));
            $summary = trim(strip_tags((string) ($node->description ?? $node->summary ?? '')));
            if ($title === '' || $link === '') {
                continue;
            }
            $items[] = [
                'title' => $title,
                'discovery_url' => $link,
                'summary' => $summary !== '' ? mb_substr($summary, 0, 2000) : null,
                'organization' => $defaultOrg,
                'category' => $this->classify($title, $defaultCategory),
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseJson(string $jsonBody, ?string $defaultCategory, ?string $defaultOrg): array
    {
        $decoded = json_decode($jsonBody, true);
        if (! is_array($decoded)) {
            return [];
        }
        $rows = $decoded['data'] ?? $decoded['items'] ?? $decoded['notices'] ?? $decoded;
        if (! is_array($rows)) {
            return [];
        }
        $items = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = trim(strip_tags((string) ($row['title'] ?? $row['name'] ?? '')));
            $link = trim((string) ($row['url'] ?? $row['link'] ?? $row['source_url'] ?? ''));
            if ($title === '' || $link === '') {
                continue;
            }
            $items[] = [
                'title' => $title,
                'discovery_url' => $link,
                'summary' => isset($row['summary']) ? mb_substr(trim(strip_tags((string) $row['summary'])), 0, 2000) : null,
                'organization' => $row['organization'] ?? $defaultOrg,
                'advertisement_number' => $row['advertisement_number'] ?? $row['adv_no'] ?? null,
                'total_vacancies' => isset($row['total_vacancies']) ? (string) $row['total_vacancies'] : null,
                'qualification' => $row['qualification'] ?? null,
                'application_closing_date' => $row['closing_date'] ?? $row['application_closing_date'] ?? null,
                'official_pdf_url' => $row['pdf_url'] ?? $row['official_pdf_url'] ?? null,
                'category' => $this->classify($title, $row['category'] ?? $defaultCategory),
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseHtml(string $htmlBody, ?string $defaultCategory, ?string $defaultOrg, ?string $baseUrl = null): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $dom->loadHTML($htmlBody, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $blockedHosts = ['twitter.com', 'www.twitter.com', 'x.com', 'facebook.com', 'www.facebook.com', 'instagram.com', 'www.instagram.com', 'youtube.com', 'www.youtube.com', 'linkedin.com', 'www.linkedin.com', 't.me', 'whatsapp.com'];
        $noisePhrases = ['about us', 'at a glance', 'contact us', 'privacy policy', 'terms', 'disclaimer', 'sitemap', 'login', 'sign in', 'register', 'feedback', 'accessibility', 'follow us', 'copyright', 'rti', 'tender', 'faq', 'screen reader', 'skip to', 'organisational chart', 'organizational chart', 'recruitment policy', 'csr ', 'annual report', 'handbook', 'manual', 'minutes', 'national importance', 'directory', 'brochure'];
        $noticeSignals = ['recruitment', 'vacancy', 'vacancies', 'notification', 'advertisement', 'advt', 'result', 'merit list', 'admit card', 'hall ticket', 'answer key', 'syllabus', 'exam', 'scholarship', 'admission', 'apply online', 'application', 'corrigendum', 'interview', 'shortlist', 'fellowship', 'apprentice', 'walk-in'];

        $items = [];
        $seen = [];
        foreach ($dom->getElementsByTagName('a') as $anchor) {
            $title = trim(preg_replace('/\s+/', ' ', $anchor->textContent) ?? '');
            $rawHref = trim($anchor->getAttribute('href'));
            if (mb_strlen($title) < 12 || $rawHref === '' || str_starts_with($rawHref, '#')) {
                continue;
            }
            $lowerHref = strtolower($rawHref);
            if (preg_match('/^(javascript|data|mailto|tel|file|ftp):/', $lowerHref)) {
                continue;
            }
            $url = $this->resolveUrl($rawHref, $baseUrl);
            if ($url === null || ! str_starts_with(strtolower($url), 'https://')) {
                continue;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (in_array($host, $blockedHosts, true)) {
                continue;
            }
            $lowerTitle = strtolower($title);
            $isNoise = false;
            foreach ($noisePhrases as $phrase) {
                if (str_contains($lowerTitle, $phrase)) {
                    $isNoise = true;
                    break;
                }
            }
            if ($isNoise) {
                continue;
            }
            $isPdf = str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.pdf');
            // Do not treat every PDF as a notice; require a genuine recruitment/exam/notice signal.
            $hasSignal = false;
            foreach ($noticeSignals as $signal) {
                if (str_contains($lowerTitle, $signal) || str_contains(strtolower($url), $signal)) {
                    $hasSignal = true;
                    break;
                }
            }
            if (! $hasSignal) {
                continue;
            }
            $dedupeKey = strtolower($url);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $items[] = [
                'title' => mb_substr($title, 0, 500),
                'discovery_url' => $url,
                'official_pdf_url' => $isPdf ? $url : null,
                'summary' => null,
                'organization' => $defaultOrg,
                'category' => $this->classify($title, $defaultCategory),
            ];
            if (count($items) >= 50) {
                break;
            }
        }

        return $items;
    }

    private function resolveUrl(string $href, ?string $baseUrl): ?string
    {
        if (str_starts_with(strtolower($href), 'https://')) {
            return $href;
        }
        if (str_starts_with(strtolower($href), 'http://')) {
            return null;
        }
        if ($baseUrl === null || $baseUrl === '') {
            return null;
        }
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $origin = 'https://'.$parts['host'];
        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }
        $dir = isset($parts['path']) ? rtrim(dirname($parts['path']), '/') : '';

        return $origin.($dir === '' || $dir === '.' ? '' : $dir).'/'.ltrim($href, './');
    }

    /**
     * Source-specific parser for NTA (`https://www.nta.gov.in/notices/`) using `li.nta-notice`.
     * Never fabricates closing dates, vacancies, or application URLs.
     *
     * @return list<array<string, mixed>>
     */
    public function parseNtaNotices(string $htmlBody, ?string $defaultCategory, ?string $defaultOrg, ?string $baseUrl = 'https://www.nta.gov.in/notices/'): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $dom->loadHTML($htmlBody, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " nta-notice ")]');
        if (! $nodes) {
            return [];
        }

        $items = [];
        $seen = [];
        foreach ($nodes as $li) {
            $anchor = $xpath->query('.//a[@href]', $li)->item(0);
            if (! $anchor instanceof \DOMElement) {
                continue;
            }
            $url = $this->resolveUrl(trim($anchor->getAttribute('href')), $baseUrl);
            if ($url === null || ! str_starts_with(strtolower($url), 'https://')) {
                continue;
            }
            $dedupeKey = strtolower($url);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $rawText = trim(preg_replace('/\s+/', ' ', $li->textContent) ?? '');
            if ($rawText === '') {
                continue;
            }
            $title = mb_substr($rawText, 0, 255);
            $isPdf = str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.pdf');
            $sourcePublicationDate = $this->parseLeadingNtaDate($rawText);

            $items[] = [
                'title' => $title,
                'discovery_url' => $url,
                'official_pdf_url' => $isPdf ? $url : null,
                'summary' => mb_substr($rawText, 0, 2000),
                'organization' => $defaultOrg ?: 'NTA',
                'category' => $this->classify($title, $defaultCategory ?: 'admissions'),
                'application_closing_date' => null,
                'total_vacancies' => null,
                'verification_evidence' => [
                    'source_publication_date' => $sourcePublicationDate,
                ],
            ];
        }

        return $items;
    }

    private function parseLeadingNtaDate(string $text): ?string
    {
        if (preg_match('/^\s*(\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4})\b/', $text, $matches) !== 1) {
            return null;
        }
        $normalized = preg_replace('/\s+/', ' ', trim($matches[1])) ?? '';
        foreach (['j M Y', 'j F Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $normalized);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    public function classify(string $title, ?string $fallback = 'jobs'): string
    {
        $lower = strtolower($title);
        $map = [
            'results' => ['result', 'merit list', 'score card', 'cut off'],
            'admit-cards' => ['admit card', 'hall ticket', 'call letter'],
            'answer-keys' => ['answer key', 'response sheet'],
            'syllabus' => ['syllabus', 'exam pattern'],
            'admissions' => ['admission', 'counselling', 'counseling'],
            'scholarships' => ['scholarship', 'fellowship'],
            'schemes' => ['yojana', 'scheme', 'pension', 'subsidy'],
            'certificate-verification' => ['certificate verification', 'document verification'],
        ];
        foreach ($map as $category => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($lower, $keyword)) {
                    return $category;
                }
            }
        }

        return in_array($fallback, self::ALLOWED_CATEGORIES, true) ? $fallback : 'jobs';
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    public function detectMissingFields(array $item): array
    {
        $missing = [];
        foreach (['organization', 'summary', 'application_closing_date', 'official_url'] as $field) {
            if (empty($item[$field])) {
                $missing[] = $field;
            }
        }

        return $missing;
    }
}
