<?php

namespace App\Services\Notices;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Throwable;

class NoticePdfExtractor
{
    public const MAX_PDF_BYTES = 5 * 1024 * 1024;

    public const MAX_TEXT_BYTES = 65536;

    public function __construct(private readonly NoticeUrlGuard $urlGuard) {}

    /**
     * Safely download an official PDF and extract text using the system `pdftotext` binary.
     *
     * @return array{ok: bool, text: ?string, error: ?string}
     */
    public function downloadAndExtract(string $pdfUrl, ?callable $textExtractor = null): array
    {
        if (! $this->urlGuard->isAllowedPublicHttpsUrl($pdfUrl)) {
            return ['ok' => false, 'text' => null, 'error' => 'Blocked non-public or non-HTTPS PDF URL.'];
        }

        try {
            $response = Http::timeout(15)
                ->connectTimeout(6)
                ->withOptions(['allow_redirects' => false])
                ->get($pdfUrl);
        } catch (Throwable $exception) {
            return ['ok' => false, 'text' => null, 'error' => 'PDF download failed: '.mb_substr($exception->getMessage(), 0, 180)];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'text' => null, 'error' => 'PDF returned HTTP '.$response->status().'.'];
        }

        $body = $response->body();
        if (strlen($body) > self::MAX_PDF_BYTES) {
            return ['ok' => false, 'text' => null, 'error' => 'PDF exceeds the 5 MB safety limit.'];
        }

        if (! str_starts_with($body, '%PDF-')) {
            return ['ok' => false, 'text' => null, 'error' => 'Downloaded file is not a valid PDF (missing %PDF- signature).'];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'sl_pdf_');
        if ($tmpFile === false) {
            return ['ok' => false, 'text' => null, 'error' => 'Unable to create temporary file.'];
        }

        try {
            file_put_contents($tmpFile, $body);
            $text = $textExtractor !== null
                ? (string) $textExtractor($tmpFile)
                : $this->runPdftotext($tmpFile);

            $text = mb_substr(trim($text), 0, self::MAX_TEXT_BYTES);

            return ['ok' => true, 'text' => $text !== '' ? $text : null, 'error' => null];
        } catch (Throwable $exception) {
            return ['ok' => false, 'text' => null, 'error' => 'PDF text extraction failed: '.mb_substr($exception->getMessage(), 0, 180)];
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * Extract only confidently identifiable fields from PDF text.
     * Missing or ambiguous values strictly remain null.
     *
     * @return array<string, mixed>
     */
    public function extractFields(string $text): array
    {
        $advNo = $this->matchFirst($text, '/\b(?:Advt\.?|Advertisement)\s*(?:No\.?|Number)[:\s]*([A-Z0-9\/\-]{3,40})/i');
        $vacancies = $this->matchFirst($text, '/\b(?:Total\s+)?Vacanc(?:y|ies)[:\s]*([0-9][0-9,]{0,10})\b/i');
        $closingDate = $this->extractDate($text, '/\b(?:Last\s+Date|Closing\s+Date|End\s+Date)[^0-9]{0,25}([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{4})/i');
        $startDate = $this->extractDate($text, '/\b(?:Start\s+Date|Opening\s+Date|Commencement)[^0-9]{0,25}([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{4})/i');
        $ageLimit = $this->matchFirst($text, '/(?:Age\s+Limit|आयु\s+सीमा)[:\s]*([^\r\n]{4,120})/iu');
        $applicationFee = $this->matchFirst($text, '/(?:Application\s+Fee|Examination\s+Fee|आवेदन\s+शुल्क)[:\s]*([^\r\n]{3,160})/iu');
        $qualification = $this->matchFirst($text, '/(?:Educational\s+Qualification|Essential\s+Qualification|शैक्षणिक\s+योग्यता)[:\s]*([^\r\n]{4,240})/iu');

        $expired = false;
        if ($closingDate !== null) {
            $expired = CarbonImmutable::parse($closingDate)->endOfDay()->isPast();
        }

        return [
            'advertisement_number' => $advNo,
            'total_vacancies' => $vacancies ? str_replace(',', '', $vacancies) : null,
            'application_start_date' => $startDate,
            'application_closing_date' => $closingDate,
            'age_limit' => $ageLimit,
            'application_fee' => $applicationFee,
            'qualification' => $qualification,
            'is_expired' => $expired,
        ];
    }

    private function runPdftotext(string $path): string
    {
        $process = new Process(['pdftotext', '-layout', $path, '-']);
        $process->setTimeout(20);
        $process->mustRun();

        return $process->getOutput();
    }

    private function matchFirst(string $text, string $pattern): ?string
    {
        if (preg_match($pattern, $text, $matches) === 1 && ! empty($matches[1])) {
            return trim($matches[1]);
        }

        return null;
    }

    private function extractDate(string $text, string $pattern): ?string
    {
        $raw = $this->matchFirst($text, $pattern);
        if ($raw === null) {
            return null;
        }
        $normalized = str_replace(['/', '.'], '-', $raw);
        foreach (['d-m-Y', 'j-n-Y'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat($format, $normalized);
                if ($parsed !== false && $parsed->format($format) === $normalized) {
                    return $parsed->toDateString();
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }
}
