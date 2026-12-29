# MonkeysLegion I18n - Tests

This directory contains the test suite for the MonkeysLegion I18n package.

## Running Tests

### Run All Tests

```bash
composer test
```

Or directly with PHPUnit:

```bash
vendor/bin/phpunit
```

### PHPUnit compatibility

The dev install uses `monkeyscloud/monkeyslegion-testing:^1.1` for the Phase 2
worker-isolation harness. Current releases in this range require PHPUnit 11,
so Composer resolves to 11 even though I18n also allows `^12.3`.
To exercise the PHPUnit 12 path, run an official PHPUnit 12.3+ PHAR with
`php /path/to/phpunit-12.phar -c phpunit.xml.dist` after installing the dev
dependencies. This tests the same suite with the PHAR runner; it is not a
Composer install of Testing alongside PHPUnit 12. Both runners use the same
XML config, with each runner validating against its own schema. There is no
change to I18n's runtime dependencies.

### Run Specific Test Suites

```bash
# Unit tests only
vendor/bin/phpunit --testsuite=Unit

# Integration tests only
vendor/bin/phpunit --testsuite=Integration

# Feature tests only
vendor/bin/phpunit --testsuite=Feature
```

### Run Specific Test File

```bash
vendor/bin/phpunit tests/Unit/TranslatorTest.php
```

### Run With Coverage

```bash
composer test-coverage
```

This generates HTML coverage report in `coverage/html/index.html`

### Run Quality Checks

```bash
# Run PHPStan + Tests
composer quality

# Run PHPStan only
composer phpstan
```

## Test Structure

```
tests/
├── bootstrap.php           # Test bootstrap file
├── fixtures/               # Test fixtures (created during tests)
├── tmp/                    # Temporary files (auto-cleaned)
│
├── Unit/                   # Unit tests (isolated components)
│   ├── TranslatorTest.php
│   ├── PluralizerTest.php
│   ├── MessageFormatterTest.php
│   └── ...
│
├── Integration/            # Integration tests (components working together)
│   ├── FileLoaderTest.php
│   ├── DatabaseLoaderTest.php
│   └── ...
│
└── Feature/               # Feature tests (complete workflows)
    ├── TranslationWorkflowTest.php
    └── ...
```

## Test Categories

### Unit Tests

Test individual classes in isolation:
- `TranslatorTest` - Core translator functionality
- `PluralizerTest` - Pluralization rules
- `MessageFormatterTest` - Parameter replacement
- `LocaleManagerTest` - Locale detection

### Integration Tests

Test components working together:
- `FileLoaderTest` - Loading from files
- `DatabaseLoaderTest` - Loading from database
- `CacheLoaderTest` - Caching functionality

### Feature Tests

Test complete user workflows:
- `TranslationWorkflowTest` - End-to-end translation
- `TranslationIsolationTest` - Sequential request-isolation conformance
- `LocaleDetectionTest` - Locale detection flow
- `DatabaseManagementTest` - File + Database workflow

### Phase 2: sequential request isolation

Run `composer test -- --filter TranslationIsolationTest` to compare a cold
English request with an equivalent request after a Spanish request on the same
fixture. The fixture exercises `LocaleMiddleware` and the bundled catalogs,
including interpolation, pluralization, English fallback and missing-key
tracking. It checks both a normal response and a downstream exception that an
outer error boundary turns into a 500. The negative control leaves locale and
missing-key state in place and verifies that Testing rejects the mismatch.

The fixture demonstrates **explicit cleanup in `finally`**: release the current
request, reset `LocaleManager` detection, restore the translator's default
locale, and clear per-request missing-key diagnostics. `LocaleMiddleware` does
not perform this cleanup itself. The test uses a PSR-7 request-backed detector
and disables session and cookie writes. It does not test native globals,
sessions, cookie emission, the global translation helper, concurrent requests,
or a production worker's lifecycle.

## Writing Tests

### Example Unit Test

```php
<?php

namespace MonkeysLegion\I18n\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use MonkeysLegion\I18n\YourClass;

final class YourClassTest extends TestCase
{
    #[Test]
    public function it_does_something(): void
    {
        $instance = new YourClass();
        
        $result = $instance->doSomething();
        
        $this->assertSame('expected', $result);
    }
}
```

### Using Data Providers

```php
#[Test]
#[DataProvider('pluralizationProvider')]
public function it_pluralizes_correctly(int $count, string $expected): void
{
    $result = $this->pluralizer->choose($message, $count, 'en');
    
    $this->assertSame($expected, $result);
}

public static function pluralizationProvider(): array
{
    return [
        [1, 'One item'],
        [5, '5 items'],
        [0, '0 items'],
    ];
}
```

### Testing with Fixtures

```php
protected function setUp(): void
{
    $this->fixturesPath = TEMP_DIR . '/my-test';
    mkdir($this->fixturesPath, 0755, true);
    
    // Create test files
    file_put_contents(
        $this->fixturesPath . '/test.json',
        json_encode(['key' => 'value'])
    );
}

protected function tearDown(): void
{
    // Clean up
    $this->removeDirectory($this->fixturesPath);
}
```

## Coverage Goals

- **Unit Tests**: Aim for 90%+ coverage
- **Integration Tests**: Focus on critical paths
- **Feature Tests**: Cover main user workflows

## Best Practices

1. **One assertion per test** (when practical)
2. **Descriptive test names** - `it_does_something_specific`
3. **Arrange-Act-Assert** pattern
4. **Clean up after tests** - Use `tearDown()`
5. **Use data providers** for multiple similar cases
6. **Mock external dependencies** in unit tests
7. **Use real components** in integration tests

## Continuous Integration

The Package quality workflow runs on pushes and pull requests. It tests PHP 8.4
and 8.5 with both the lowest and latest compatible stable dependencies. All four
jobs validate the manifest, check platform requirements and dependency advisories,
and run the full Unit, Integration, and Feature suites. Require the single
`Quality gate` check in branch protection: it requires a successful matrix and
confirmation that all four jobs finished their checks. The workflow does not
enforce a coverage threshold.

PHPStan level 9 runs on the latest-dependency jobs only. The baseline records 15
existing findings by message, identifier, path, and count; two stale ignore
patterns were removed. Keep unmatched-ignore reporting enabled and fix findings
before removing their baseline entries. The lowest jobs verify runtime and test
compatibility, not compatibility with the oldest PHPStan analyzer.

### Reproduce a CI job locally

Use a disposable checkout (the commands change its `composer.json` and recreate
its ignored lock file), with PHP 8.4 or 8.5, `intl`, `mbstring`, and a current
Composer 2 release. Start fresh for each PHP/dependency combination:

```bash
composer validate --strict
composer config minimum-stability stable
# Latest lane; add --prefer-lowest to this command for the lowest lane.
composer update --no-interaction --prefer-dist --no-scripts --prefer-stable
composer check-platform-reqs --lock
composer audit --locked
vendor/bin/phpunit --do-not-cache-result
# Latest lane only:
composer phpstan
```

Stable-only resolution is applied to the disposable checkout, not the published
manifest. Do not commit the generated `composer.lock`.

## Troubleshooting

### Tests Fail with "File not found"

Make sure temp directory exists and is writable:

```bash
mkdir -p tests/tmp
chmod 755 tests/tmp
```

### Memory Limit Errors

Increase PHP memory limit:

```bash
php -d memory_limit=-1 vendor/bin/phpunit
```

### Slow Tests

Run tests in parallel:

```bash
vendor/bin/phpunit --parallel=4
```

## Contributing

When adding new features:

1. Write tests first (TDD)
2. Ensure all tests pass
3. Maintain coverage above 80%
4. Add integration tests for complex features
5. Add feature tests for new workflows

## Questions?

See the main [README.md](../README.md) for more information.
