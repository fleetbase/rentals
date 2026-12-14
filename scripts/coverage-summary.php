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

$failUnder = null;

foreach (array_slice($argv, 2) as $argument) {
    if (str_starts_with($argument, '--fail-under=')) {
        $failUnder = (float) substr($argument, strlen('--fail-under='));
    }
}

if ($failUnder !== null && ($lineCoverage < $failUnder || $methodCoverage < $failUnder || $classCoverage < $failUnder)) {
    fwrite(STDERR, sprintf("Coverage is below the required %.2f%% threshold.\n", $failUnder));
    exit(1);
}
