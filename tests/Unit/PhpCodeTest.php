<?php

declare(strict_types=1);

use Grazulex\LaravelTurbomaker\Schema\Relationship;
use Grazulex\LaravelTurbomaker\Schema\Schema;
use Grazulex\LaravelTurbomaker\Support\PhpCode;

/**
 * Tokens of a PHP expression, without the open tag and whitespace
 *
 * @return list<int|string>
 */
function phpExpressionTokens(string $expression): array
{
    $tokens = array_slice(token_get_all('<?php '.$expression.';'), 1);

    return array_values(array_map(
        fn ($token) => is_array($token) ? $token[0] : $token,
        array_filter($tokens, fn ($token): bool => ! is_array($token) || $token[0] !== T_WHITESPACE)
    ));
}

it('writes any string as a single PHP string literal', function (string $value): void {
    $literal = PhpCode::string($value);

    expect(phpExpressionTokens($literal))->toBe([T_CONSTANT_ENCAPSED_STRING, ';'])
        ->and(stripcslashes(mb_substr($literal, 1, -1)))->toBe($value);
})->with([
    'plain' => ['title'],
    'quote' => ["it's"],
    'code' => ["x'.system('id').'"],
    'trailing backslash' => ['path\\'],
    'backslash quote' => ["a\\'.phpinfo().'"],
]);

it('writes scalars as PHP literals', function (): void {
    expect(PhpCode::scalar('draft'))->toBe("'draft'")
        ->and(PhpCode::scalar(0))->toBe('0')
        ->and(PhpCode::scalar(1.5))->toBe('1.5')
        ->and(PhpCode::scalar(true))->toBe('true')
        ->and(PhpCode::scalar(false))->toBe('false')
        ->and(PhpCode::scalar(null))->toBe('null');
});

it('refuses non scalar default values', function (): void {
    PhpCode::scalar(['a']);
})->throws(InvalidArgumentException::class);

it('accepts identifiers and class names only', function (): void {
    expect(PhpCode::isIdentifier('BlogPost'))->toBeTrue()
        ->and(PhpCode::isIdentifier('blog_post2'))->toBeTrue()
        ->and(PhpCode::isIdentifier('../Post'))->toBeFalse()
        ->and(PhpCode::isIdentifier('Post;'))->toBeFalse()
        ->and(PhpCode::isIdentifier('2Post'))->toBeFalse()
        ->and(PhpCode::className('\\App\\Models\\User'))->toBe('\\App\\Models\\User')
        ->and(PhpCode::thisProperty('title'))->toBe('$this->title')
        ->and(PhpCode::thisProperty("odd'name"))->toBe("\$this->{'odd\\'name'}");

    expect(fn () => PhpCode::className("User::class); system('id'); //"))->toThrow(InvalidArgumentException::class);
});

it('keeps schema values inside string literals in the code helpers', function (): void {
    $payload = "x'.system('id').'";
    $schema = Schema::fromArray('Note', [
        'fields' => [
            $payload => ['type' => 'string', 'default' => $payload, 'validation' => ["in:{$payload}"]],
        ],
        'relationships' => [
            'author' => ['type' => 'belongsTo', 'model' => 'User', 'foreign_key' => $payload],
        ],
    ]);

    $code = implode("\n", [
        $schema->generateFillableArray(),
        $schema->generateMigrationFieldsString(),
        $schema->generateFactoryDefinitionsString(),
        $schema->generateValidationRulesString(),
        $schema->generateUpdateValidationRulesString(),
        $schema->generateResourceFieldsString(),
        $schema->generateRelationshipMethods(),
    ]);

    $tokens = token_get_all('<?php '.$code);
    $calls = array_filter($tokens, fn ($token): bool => is_array($token) && $token[0] === T_STRING && $token[1] === 'system');

    expect($calls)->toBe([])
        ->and($code)->toContain("'x\\'.system(\\'id\\').\\''");
});

it('refuses relationship models and names that are not class names', function (): void {
    $relationship = Relationship::fromArray('author', ['type' => 'belongsTo', 'model' => "User::class); system('id'); //"]);

    $relationship->generateMethod();
})->throws(InvalidArgumentException::class);

it('refuses traits that are not class names', function (): void {
    Schema::fromArray('Note', ['options' => ['traits' => ["Foo; system('id')"]]])->getModelTraits();
})->throws(InvalidArgumentException::class);
