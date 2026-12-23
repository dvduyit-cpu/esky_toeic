<?php

namespace App\Support;

use App\Models\ExamAttempt;
use App\Models\SoftwareSetting;
use Dompdf\Dompdf;
use Dompdf\Options;

final class AttemptPdf
{
    public static function render(ExamAttempt $attempt): string
    {
        return self::renderMany([$attempt]);
    }

    public static function renderMany(iterable $attempts): string
    {
        $attempts = collect($attempts);
        if ($attempts->isNotEmpty() && $attempts->every(fn ($attempt) => $attempt->access->exam->exam_track === 'toeic'
            && count($attempt->questions_snapshot ?? []) <= 200
            && collect($attempt->questions_snapshot)->every(fn ($q) => ($q['kind'] ?? 'mcq') === 'mcq')
        )) {
            return ToeicScorecardPdf::render($attempts);
        }
        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsFontSubsettingEnabled(true);
        $options->setTempDir(sys_get_temp_dir());
        $options->setFontCache(storage_path('framework/cache'));
        $documents = [];
        $styles = [];
        $branding = SoftwareSetting::current();
        $exportedAt = now('Asia/Bangkok');
        foreach ($attempts as $index => $attempt) {
            $compact = $attempt->access->exam->exam_track === 'toeic'
                && count($attempt->questions_snapshot) <= 200
                && collect($attempt->questions_snapshot)->every(fn ($question) => ($question['kind'] ?? 'mcq') === 'mcq');
            $images = [];
            foreach ($compact ? [] : $attempt->questions_snapshot as $question) {
                $path = $question['media_path'] ?? null;
                if (! is_string($path) || ! preg_match('/\.(png|jpe?g|gif|webp)$/i', $path)) {
                    continue;
                }
                $base = realpath(storage_path('app/public'));
                $file = realpath(storage_path('app/public/'.$path));
                if (! $base || ! $file || ! str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $base).'/')) {
                    continue;
                }
                $mime = @getimagesize($file)['mime'] ?? null;
                if (in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
                    $images[$path] = 'data:'.$mime.';base64,'.base64_encode(file_get_contents($file));
                }
            }
            $html = view($compact ? 'pdf.scorecard' : 'pdf.attempt', compact('attempt', 'branding', 'images', 'exportedAt'))->render();
            preg_match('~<style>(.*?)</style>~s', $html, $css);
            preg_match('~<body>(.*?)</body>~s', $html, $body);
            $scope = 'document-'.$index;
            $styles[] = preg_replace_callback('/([^{}]+)\{([^{}]*)\}/', function ($rule) use ($scope) {
                $selector = trim($rule[1]);
                if (str_starts_with($selector, '@')) {
                    return $rule[0];
                }
                $selectors = array_map(fn ($s) => trim($s) === 'body' ? '.'.$scope : '.'.$scope.' '.trim($s), explode(',', $selector));

                return implode(',', $selectors).'{'.$rule[2].'}';
            }, $css[1]);
            $documents[] = '<div class="'.$scope.'"'.($documents ? ' style="page-break-before:always"' : '').'>'.$body[1].'</div>';
        }
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml('<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8"><style>'.implode("\n", $styles).'</style></head><body>'.implode("\n", $documents).'</body></html>', 'UTF-8');
        $pdf->render();
        $pdf->getCanvas()->page_text(475, 810, '{PAGE_NUM} / {PAGE_COUNT}', 'DejaVu Sans', 8, [0.35, 0.4, 0.5]);

        return $pdf->output();
    }
}
