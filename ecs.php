<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\ClassNotation\VisibilityRequiredFixer;
use PhpCsFixer\Fixer\ControlStructure\TrailingCommaInMultilineFixer;
use PhpCsFixer\Fixer\FunctionNotation\FunctionDeclarationFixer;
use PhpCsFixer\Fixer\FunctionNotation\MethodArgumentSpaceFixer;
use PhpCsFixer\Fixer\Import\NoUnusedImportsFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;
use Symplify\EasyCodingStandard\ValueObject\Set\SetList;

return ECSConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __FILE__,
    ])
    ->withSkip([
        __DIR__ . '/tests/_craft/storage',
        MethodArgumentSpaceFixer::class,
    ])
    ->withSets([
        SetList::PSR_12,
    ])

    // Preserve Craft's PSR-12 customizations without its ECS 10 dependency pin.
    // https://github.com/craftcms/ecs/tree/3823f98/sets
    ->withConfiguredRule(FunctionDeclarationFixer::class, [
        'closure_function_spacing' => FunctionDeclarationFixer::SPACING_NONE,
        'closure_fn_spacing' => FunctionDeclarationFixer::SPACING_NONE,
    ])
    ->withConfiguredRule(VisibilityRequiredFixer::class, [
        'elements' => ['const', 'method', 'property'],
    ])
    ->withConfiguredRule(TrailingCommaInMultilineFixer::class, [
        'elements' => ['arrays', 'parameters'],
    ])
    ->withRules([NoUnusedImportsFixer::class]);
