<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())->setRules(['@PSR12' => true,
    'array_indentation' => true,
    'whitespace_after_comma_in_array' => true,
    'class_attributes_separation' => ['elements' => ['method' => 'one', 'const' => 'one']],
    'single_import_per_statement' => ['group_to_single_imports' => true],
    'blank_line_after_opening_tag' => true,
    'concat_space' => ['spacing' => 'one'],
    'cast_spaces' => true,
    'statement_indentation' => true,
    'no_spaces_around_offset' => true, 'single_quote' => true, 'array_syntax' => ['syntax' => 'short'], 'no_unused_imports' => true, 'ordered_imports' => true, 'blank_line_before_statement' => ['statements' => ['return', 'throw']], 'method_argument_space' => ['on_multiline' => 'ensure_fully_multiline']])->setFinder(Finder::create()->in(['src', 'tests', 'database', 'public', 'docker/mock'])->append(['bin/console', 'bin/benchmark.php', '.php-cs-fixer.dist.php']));
