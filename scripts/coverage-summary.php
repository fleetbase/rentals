<?php

declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "Usage: php scripts/coverage-summary.php <clover.xml> [--fail-under=100]\n");
    exit(2);
}

$cloverPath = $argv[1];

if (!is_file($cloverPath)) {
    fwrite(STDERR, "Coverage report not found: {$cloverPath}\n");
    exit(2);
}

$xml = simplexml_load_file($cloverPath);

if ($xml === false) {
    fwrite(STDERR, "Unable to parse Clover report: {$cloverPath}\n");
    exit(2);
}

$projectMetrics = $xml->project->metrics;

if ($projectMetrics === null) {
    fwrite(STDERR, "Clover report does not contain project metrics.\n");
    exit(2);
}

$totalStatements   = (int) $projectMetrics['statements'];
$coveredStatements = (int) $projectMetrics['coveredstatements'];
$totalMethods      = (int) $projectMetrics['methods'];
$coveredMethods    = (int) $projectMetrics['coveredmethods'];
$totalClasses      = 0;
$coveredClasses    = 0;

foreach ($xml->xpath('//class') ?: [] as $class) {
    $metrics = $class->metrics;

    if ($metrics === null) {
        continue;
    }

    ++$totalClasses;

    $classStatements        = (int) $metrics['statements'];
    $classCoveredStatements = (int) $metrics['coveredstatements'];

    if ($classStatements === $classCoveredStatements) {
        ++$coveredClasses;
    }
}

$percentage = static fn (int $covered, int $total): float => $total === 0 ? 100.0 : ($covered / $total) * 100;

$lineCoverage   = $percentage($coveredStatements, $totalStatements);
$methodCoverage = $percentage($coveredMethods, $totalMethods);
$classCoverage  = $percentage($coveredClasses, $totalClasses);

printf("Lines:   %6.2f%% (%d/%d)\n", $lineCoverage, $coveredStatements, $totalStatements);
printf("Methods: %6.2f%% (%d/%d)\n", $methodCoverage, $coveredMethods, $totalMethods);
printf("Classes: %6.2f%% (%d/%d, derived from per-class statement metrics)\n", $classCoverage, $coveredClasses, $totalClasses);

$failUnder      = null;
$failUnderLines = null;
$requireFull    = [];

foreach (array_slice($argv, 2) as $argument) {
    if (str_starts_with($argument, '--fail-under=')) {
        $failUnder = (float) substr($argument, strlen('--fail-under='));
    } elseif (str_starts_with($argument, '--fail-under-lines=')) {
        $failUnderLines = (float) substr($argument, strlen('--fail-under-lines='));
    } elseif (str_starts_with($argument, '--require-full=')) {
        $requireFull = array_filter(array_map('trim', explode(',', substr($argument, strlen('--require-full=')))));
    }
}

$failed = false;

if ($failUnder !== null && ($lineCoverage < $failUnder || $methodCoverage < $failUnder || $classCoverage < $failUnder)) {
    fwrite(STDERR, sprintf("Coverage is below the required %.2f%% threshold.\n", $failUnder));
    $failed = true;
}

if ($failUnderLines !== null && $lineCoverage < $failUnderLines) {
    fwrite(STDERR, sprintf("Line coverage is below the required %.2f%%.\n", $failUnderLines));
    $failed = true;
}

// --require-full: every source file under these paths (relative to server/src) must be fully covered.
if ($requireFull !== []) {
    $checked = 0;
    foreach ($xml->xpath('//file') as $file) {
        $name = str_replace('\\', '/', (string) $file['name']);
        $relative = str_contains($name, '/server/src/') ? substr($name, strpos($name, '/server/src/') + strlen('/server/src/')) : $name;
        $matches = array_filter($requireFull, fn (string $path) => $relative === $path || str_starts_with($relative, rtrim($path, '/') . '/'));
        if ($matches === []) {
            continue;
        }
        $checked++;
        $metrics = $file->metrics;
        $missed  = (int) $metrics['statements'] - (int) $metrics['coveredstatements'];
        if ($missed > 0) {
            fwrite(STDERR, sprintf("%s must be fully covered: %d line(s) are not.\n", $relative, $missed));
            $failed = true;
        }
    }
    printf("Fully covered: %d file(s) checked under %s\n", $checked, implode(', ', $requireFull));
    if ($checked === 0) {
        fwrite(STDERR, "--require-full matched no files.\n");
        $failed = true;
    }
}

exit($failed ? 1 : 0);
