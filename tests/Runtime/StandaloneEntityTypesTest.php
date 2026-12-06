<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\EntityTypePass;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\ComposedApp\src\Model\Article;
use Middag\Framework\Tests\Fixtures\ComposedApp\src\Model\CourseType;
use Middag\Framework\Tests\Fixtures\ComposedApp\src\Model\Note;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The standalone composition fills the entity type registry from the
 * discovered `#[EntityType]` models, including the ones marked `#[Exclude]`,
 * and `EntityTypeInterface` classes.
 *
 * @internal
 */
#[CoversClass(EntityTypePass::class)]
final class StandaloneEntityTypesTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function theDiscoveredEntityTypesAreRegistered(): void
    {
        AbstractFacade::setFacadeContainer(null);
        $app = StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');

        $response = $app->handle(Request::create('/entity-types'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'article' => [Article::class, 'Article'],
            'course' => [CourseType::class, 'Course'],
            'note' => [Note::class, 'Note'],
        ], json_decode((string) $response->getContent(), true));
    }
}
