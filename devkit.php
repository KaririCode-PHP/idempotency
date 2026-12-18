<?php

declare(strict_types=1);

// KaririCode Devkit (kcode) installs the toolchain into .kcode/ and runs it
// with the configs committed at the root (CONTRIBUTING.md). Versions are exact, so
// every run uses the toolchain the gates were last verified with (§32). The
// profile is explicit: since Devkit 1.4.0 the kariricode profile follows
// from the package name only as a compatibility bridge.
return [
    'quality_profile' => 'kariricode',
    'root_configs' => true,
    'tools' => [
        'phpunit' => '11.5.56',
        'phpstan' => '2.3.7',
        'psalm' => '6.19.1',
        'php-cs-fixer' => '3.95.27',
        'infection/infection' => '0.35.5',
        'tomasvotruba/cognitive-complexity' => '1.2.0',
    ],
    // Instruction lane of the request path (Specification 4.8.1 §13.4,
    // E-078; ADR-005): composer perf-cachegrind, which needs Valgrind.
    'performance' => [
        'benchmarks' => [
            'idempotency-http' => ['script' => 'tools/quality/lane-http.php'],
        ],
        'modes' => ['opcache', 'jit'],
        'tolerance' => 0.01,
        'instruction_baseline' => 'tools/quality/devkit-instructions.json',
    ],
    // kcode assure runs the gates of `composer check` as one decision:
    // `fast` while working, `standard` before a push.
    'assurance' => [
        'profiles' => [
            'fast' => [
                'complexity' => ['required' => true, 'arguments' => ['src', 'tools/complexity-baseline.json']],
                'performance' => true,
            ],
            'standard' => [
                'complexity' => ['required' => true, 'arguments' => ['src', 'tools/complexity-baseline.json']],
                'performance' => true,
                'mutation' => ['required' => true, 'arguments' => ['--threads=max', '--no-progress']],
                'secrets' => true,
            ],
        ],
    ],
];
