<?php

/**
 * Runs PHPMD and the cognitive complexity check (cognitive.xml) over src/ and
 * fails when a score is worse than the one recorded in
 * tools/quality.json. A PHPMD baseline would not do: it ignores a listed method
 * from then on, however complex it gets.
 *
 *   php tools/quality.php                          check
 *   php tools/quality.php --update                 record the current scores
 *   php tools/quality.php --coverage=clover.xml    Markdown table of the most complex methods
 */

declare(strict_types=1);

const SCORES = __DIR__.'/quality.json';

/** @return array<string, int> "Class::method Rule" => the measured value, or the number of findings for rules without one */
function measure(): array
{
    $root = dirname(__DIR__);
    $command = [PHP_BINARY, $root.'/bin/phpmd', 'analyze', '--no-progress', '--threads', '1', '--format', 'json', '--ruleset', $root.'/phpmd.xml', $root.'/src'];
    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes, $root); // $root has pdepend.yml.dist
    if (!is_resource($process)) {
        fail('Could not start PHPMD.');
    }
    $report = json_decode((string) stream_get_contents($pipes[1]), true);
    proc_close($process);
    if (!is_array($report) || !isset($report['files']) || ($report['errors'] ?? []) !== []) {
        fail('PHPMD did not finish: '.json_encode($report['errors'] ?? null));
    }

    $scores = [];
    foreach ($report['files'] as $file) {
        foreach ($file['violations'] as $violation) {
            $name = $violation['class'] ?? basename($file['file'], '.php');
            if (null !== ($violation['method'] ?? null)) {
                $name .= '::'.$violation['method'];
            }
            $key = $name.' '.$violation['rule'];
            $scores[$key] = preg_match('/ has (?:an? [\w ]+ of )?(\d+)/', $violation['description'], $match)
                ? (int) $match[1]
                : ($scores[$key] ?? 0) + 1;
        }
    }
    $scores += cognitive($root);
    ksort($scores);

    return $scores;
}

/** @return array<string, int> */
function cognitive(string $root): array
{
    $command = [PHP_BINARY, $root.'/bin/phpcs', '--standard='.__DIR__.'/cognitive.xml', '--report=json', '--no-cache', '-q', $root.'/src'];
    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) {
        fail('Could not start PHP_CodeSniffer.');
    }
    $report = json_decode((string) stream_get_contents($pipes[1]), true);
    proc_close($process);
    if (!is_array($report) || !isset($report['files']) || [] === $report['files']) {
        fail('PHP_CodeSniffer did not finish.');
    }

    $scores = [];
    foreach ($report['files'] as $file => $result) {
        foreach ($result['messages'] as $message) {
            if (!preg_match('/^Cognitive complexity for "(\w+)" is (\d+)/', $message['message'], $match)) {
                fail("PHP_CodeSniffer: $file: ".$message['message']);
            }
            $scores[basename($file, '.php').'::'.$match[1].' CognitiveComplexity'] = (int) $match[2];
        }
    }

    return $scores;
}

/** @param array<string, int> $scores */
function check(array $scores): int
{
    $recorded = json_decode((string) file_get_contents(SCORES), true, 512, JSON_THROW_ON_ERROR);
    $worse = 0;
    $better = 0;
    foreach ($scores + $recorded as $key => $_) {
        $was = $recorded[$key] ?? null;
        $now = $scores[$key] ?? null;
        if (null !== $now && (null === $was || $now > $was)) {
            ++$worse;
            echo "worse   $key: ", $was ?? 'within the limit', " -> $now\n";
        } elseif ($now !== $was) {
            ++$better;
            echo "better  $key: $was -> ", $now ?? 'within the limit', "\n";
        }
    }
    if ($worse > 0) {
        echo "\n$worse worse. Simplify the code, or record the new scores with: composer quality:update\n";

        return 1;
    }
    echo $better > 0 ? "\nRecord the improvement with: composer quality:update\n" : 'No score is worse ('.count($scores)." recorded).\n";

    return 0;
}

/** @param array<string, int> $scores */
function table(string $clover, array $scores): void
{
    $xml = simplexml_load_file($clover);
    if (false === $xml) {
        fail("Could not read $clover.");
    }
    $rows = [];
    foreach ($xml->xpath('//file') ?: [] as $file) {
        $class = basename((string) $file['name'], '.php');
        $method = null;
        foreach ($file->line as $line) {
            if ('method' === (string) $line['type']) {
                $method = $class.'::'.$line['name'];
                $rows[$method] = ['conditions' => (int) $line['complexity'], 'crap' => (float) $line['crap'], 'lines' => 0, 'covered' => 0];
            } elseif (null !== $method) {
                ++$rows[$method]['lines'];
                $rows[$method]['covered'] += (int) $line['count'] > 0 ? 1 : 0;
            }
        }
    }
    uasort($rows, static fn (array $a, array $b): int => [$b['conditions'], $b['crap']] <=> [$a['conditions'], $a['crap']]);

    echo "| Method | Cognitive | Conditions | Paths | Code lines | Covered | CRAP |\n|---|---:|---:|---:|---:|---:|---:|\n";
    foreach (array_slice($rows, 0, 20, true) as $method => $row) {
        $paths = $scores["$method NPathComplexity"] ?? null;
        printf(
            "| `%s` | %s | %d | %s | %d | %d%% | %d |\n",
            $method,
            $scores["$method CognitiveComplexity"] ?? 'up to 15',
            $row['conditions'],
            null === $paths ? 'up to 200' : number_format($paths),
            $row['lines'],
            0 === $row['lines'] ? 100 : (int) floor(100 * $row['covered'] / $row['lines']),
            (int) round($row['crap'])
        );
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(2);
}

$options = getopt('', ['update', 'coverage:']);
$scores = measure();
if (isset($options['update'])) {
    file_put_contents(SCORES, json_encode($scores, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    echo count($scores), " scores recorded.\n";
} elseif (is_string($options['coverage'] ?? null)) {
    table($options['coverage'], $scores);
} else {
    exit(check($scores));
}
