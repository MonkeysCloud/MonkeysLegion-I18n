<?php

declare(strict_types=1);

namespace MonkeysLegion\I18n\Tests\Feature;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Http\Message\ServerRequest;
use MonkeysLegion\Http\Message\Stream;
use MonkeysLegion\Http\Message\Uri;
use MonkeysLegion\I18n\Contract\LocaleDetectorInterface;
use MonkeysLegion\I18n\LocaleManager;
use MonkeysLegion\I18n\Middleware\LocaleMiddleware;
use MonkeysLegion\I18n\Translator;
use MonkeysLegion\I18n\TranslatorFactory;
use MonkeysLegion\Testing\WorkerTestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class TranslationIsolationTest extends WorkerTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function warmupOutcomes(): iterable
    {
        yield 'successful translation' => [false];
        yield 'downstream throws after translation' => [true];
    }

    #[DataProvider('warmupOutcomes')]
    public function testEnglishProbeMatchesColdWorkerAfterSpanishRequest(bool $fail): void
    {
        $this->assertRequestIsolation(
            boot: static fn () => new TranslationWorker(resetBetweenRequests: true),
            first: static fn () => self::request('es', $fail),
            second: static fn () => self::request(),
        );
    }

    #[DataProvider('warmupOutcomes')]
    public function testWarmupTranslatesInSpanishAndUsesTheErrorBoundary(bool $fail): void
    {
        $worker = new TranslationWorker(resetBetweenRequests: false);
        $response = $worker->handle(self::request('es', $fail));

        self::assertSame($fail ? 500 : 200, $response->getStatusCode());
        if (!$fail) {
            self::assertSame('es', $response->getHeaderLine('Content-Language'));
            self::assertSame([
                'welcome' => '¡Hola, Yorch! Bienvenido a nuestra plataforma.',
                'messages' => '2 mensajes',
                'validation' => 'The name field is required.',
                'missing' => ['es.messages.not_in_catalog'],
            ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
        }

        // Even the throwing request must have exercised the real locale and missing-key state.
        $probe = $worker->handle(self::request());
        self::assertSame('es', $probe->getHeaderLine('Content-Language'));
        self::assertSame(
            ['es.messages.not_in_catalog'],
            json_decode((string) $probe->getBody(), true, flags: JSON_THROW_ON_ERROR)['missing'],
        );
    }

    #[DataProvider('warmupOutcomes')]
    public function testHarnessRejectsRetainedTranslationState(bool $fail): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('The probe response or worker state changed');

        $this->assertRequestIsolation(
            boot: static fn () => new TranslationWorker(resetBetweenRequests: false),
            first: static fn () => self::request('es', $fail),
            second: static fn () => self::request(),
        );
    }

    private static function request(?string $locale = null, bool $fail = false): ServerRequestInterface
    {
        return (new ServerRequest(
            method: 'GET',
            uri: new Uri('/welcome'),
            body: Stream::empty(),
            headers: $locale === null ? [] : ['Accept-Language' => $locale],
        ))->withAttribute('failAfterTranslation', $fail);
    }
}

/** In-process, sequential fixture; its locale detector reads only the current PSR-7 request. */
final class TranslationWorker implements RequestHandlerInterface, LocaleDetectorInterface
{
    private readonly LocaleManager $manager;
    private readonly Translator $translator;
    private readonly LocaleMiddleware $middleware;
    private readonly RequestHandlerInterface $page;
    private ?ServerRequestInterface $request = null;

    public function __construct(private readonly bool $resetBetweenRequests)
    {
        $this->manager = new LocaleManager(defaultLocale: 'en', supportedLocales: ['en', 'es']);
        $this->manager->addDetector($this);
        $this->translator = TranslatorFactory::create([
            'path' => dirname(__DIR__, 2) . '/resources/lang',
            'locale' => $this->manager->getDefaultLocale(),
            'fallback' => 'en',
            'track_missing' => true,
        ]);
        $this->middleware = new LocaleMiddleware($this->manager, $this->translator, setSession: false, setCookie: false);
        $this->page = new TranslationPage($this->translator);
    }

    public function detect(): ?string
    {
        $locale = $this->request?->getHeaderLine('Accept-Language');

        return $locale === '' ? null : $locale;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->request = $request;

        try {
            return $this->middleware->process($request, $this->page);
        } catch (TranslationPageFailure) {
            // Model an outer HTTP error boundary so the harness can send the probe.
            return Response::json(['error' => 'Translation page failed'], 500);
        } finally {
            $this->request = null;
            if ($this->resetBetweenRequests) {
                $this->manager->reset();
                $this->translator->setLocale($this->manager->getDefaultLocale());
                $this->translator->clearMissingTranslations();
            }
        }
    }
}

final class TranslationPage implements RequestHandlerInterface
{
    public function __construct(private readonly Translator $translator) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->hasHeader('Accept-Language')) {
            $this->translator->trans('messages.not_in_catalog');
        }

        $data = [
            'welcome' => $this->translator->trans('messages.welcome.message', ['name' => 'Yorch']),
            'messages' => $this->translator->choice('messages.messages.count', 2),
            'validation' => $this->translator->trans('validation.required', ['field' => 'name']),
            'missing' => $this->translator->getMissingTranslations(),
        ];

        if ($request->getAttribute('failAfterTranslation') === true) {
            throw new TranslationPageFailure();
        }

        return Response::json($data)->withHeader('Content-Language', $this->translator->getLocale());
    }
}

final class TranslationPageFailure extends RuntimeException {}
