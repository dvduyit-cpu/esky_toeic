<?php

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\ExamAttempt;
use App\Models\ExamRound;
use App\Models\User;
use App\Support\AttemptPdf;
use App\Support\AttemptPdfArchive;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;

// Standalone regression check: no connection to the application's real database.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
Schema::create('software_settings', function ($table) {
    $table->id();
    $table->text('data')->nullable();
});

$questions = [];
$answers = [];
foreach (range(1, 200) as $number) {
    $part = match (true) {
        $number <= 6 => 1, $number <= 31 => 2, $number <= 70 => 3,
        $number <= 100 => 4, $number <= 130 => 5, $number <= 146 => 6,
        default => 7,
    };
    $questions[] = ['id' => $number, 'part' => $part, 'correct_option' => 'A'];
    if ($number % 3 !== 0) {
        $answers[$number] = $number % 3 === 1 ? 'A' : 'B';
    }
}
$access = new ExamAccess;
$access->setRelation('exam', new Exam(['title' => 'Đề kiểm tra TOEIC 200 câu', 'exam_track' => 'toeic']));
$access->setRelation('user', new User(['name' => 'Nguyễn Văn An', 'email' => 'TS000123']));
$access->setRelation('round', new ExamRound(['name' => 'Khóa kiểm tra PDF']));
$attempts = [];
foreach (range(1, 100) as $number) {
    $attempt = new ExamAttempt(['id' => $number, 'attempt_number' => 1, 'questions_snapshot' => $questions, 'answers' => $answers, 'correct_count' => 67, 'submitted_at' => now()]);
    $studentAccess = clone $access;
    $student = clone $access->user;
    $student->id = $number;
    $student->email = 'TS'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    $studentAccess->setRelation('user', $student);
    $attempt->id = $number;
    $attempt->setRelation('access', $studentAccess);
    $attempts[] = $attempt;
}
$started = microtime(true);
if (($argv[1] ?? null) === '--zip') {
    $path = AttemptPdfArchive::create(collect($attempts));
    $zip = new ZipArchive;
    $zip->open($path);
    $files = $zip->numFiles;
    $zip->close();
    unlink($path);
    echo json_encode(['files' => $files, 'peak_bytes' => memory_get_peak_usage(true), 'seconds' => microtime(true) - $started], JSON_THROW_ON_ERROR);
    exit;
}
$pdf = AttemptPdf::renderMany($attempts);
preg_match_all('~/Type\s*/Page\b~', $pdf, $pages);
if (isset($argv[1])) {
    file_put_contents($argv[1], $pdf);
}
echo json_encode(['pages' => count($pages[0]), 'peak_bytes' => memory_get_peak_usage(true), 'seconds' => microtime(true) - $started], JSON_THROW_ON_ERROR);
