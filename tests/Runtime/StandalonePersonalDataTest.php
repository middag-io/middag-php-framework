<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\PersonalDataApp\Modules\Off\OffModule;
use Middag\Framework\Tests\Fixtures\PersonalDataApp\Modules\Shop\ShopModule;
use Middag\Framework\Tests\Privacy\Support\ShopTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The places of the application and of its enabled modules are found by
 * themselves, also on a boot from the dumped container.
 *
 * @internal
 */
#[CoversClass(PersonalData::class)]
final class StandalonePersonalDataTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/PersonalDataApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        $this->release();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function thePlacesOfTheApplicationAndOfItsModulesAreErasedInOneStep(): void
    {
        foreach (['compiled', 'from the dump'] as $boot) {
            $data = $this->personalData();
            ShopTable::create();
            ShopTable::order(7);
            ShopTable::order(7, 'invoice 1');
            ShopTable::order(8);

            $names = $data->names();
            sort($names);
            $this->assertSame(['app.profiles', 'shop.orders'], $names, $boot);

            $result = $data->erase(7);

            $this->assertTrue($result->isComplete());
            $this->assertSame(1, $result->places['shop.orders']->erased);
            $this->assertSame(['tax_law' => 1], $result->places['shop.orders']->kept);
            $this->assertSame(1, $data->export(8, static function (): void {})->exported['shop.orders']);
            $this->release();
        }
    }

    /**
     * The limit that the documentation states: a module that is switched off has
     * no service, so its place is not called and the answer does not name it.
     */
    #[Test]
    public function thePlaceOfAModuleThatIsSwitchedOffIsNotReached(): void
    {
        $this->assertNotContains('off.notes', $this->personalData()->names());
    }

    #[Test]
    public function theMessagesOfTheDatabaseAreAPlaceAlsoFromTheDump(): void
    {
        $database = (string) tempnam(sys_get_temp_dir(), 'mfw-personal-');

        try {
            foreach (['compiled', 'from the dump'] as $boot) {
                $data = $this->personalData(['async' => 'doctrine://default', 'failed' => 'doctrine://default?queue_name=failed'], 'pdo-sqlite:///' . $database);

                $this->assertContains('middag.messages', $data->names(), $boot);
                $this->assertTrue($data->eraseFrom('middag.messages', 7)->nothingToErase(), $boot);
                $this->release();
            }
        } finally {
            unlink($database);
        }
    }

    /**
     * @param array<string, string> $transports
     */
    private function personalData(array $transports = [], ?string $databaseUrl = null): PersonalData
    {
        $data = StandaloneApp::create(
            projectDir: self::APP,
            authenticator: NoAuthenticator::None,
            debug: false,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            modules: [ShopModule::class, OffModule::class],
            transports: $transports,
            failureTransport: $transports === [] ? null : 'failed',
            databaseUrl: $databaseUrl,
        )->container()->get(PersonalData::class);
        $this->assertInstanceOf(PersonalData::class, $data);

        return $data;
    }

    private function release(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::resetSlot();
    }
}
