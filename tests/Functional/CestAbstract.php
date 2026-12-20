<?php

declare(strict_types=1);

namespace Functional;

use App\Acl;
use App\Doctrine\ReloadableEntityManagerInterface;
use App\Entity\ApiKey;
use App\Entity\Repository\SettingsRepository;
use App\Entity\Repository\StationRepository;
use App\Entity\Repository\StorageLocationRepository;
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Settings;
use App\Entity\Station;
use App\Entity\StationMedia;
use App\Entity\StorageLocationAdapter\StorageLocationAdapterInterface;
use App\Entity\User;
use App\Enums\GlobalPermissions;
use App\Environment;
use App\Flysystem\Adapter\ExtendedAdapterInterface;
use App\Flysystem\RemoteFilesystem;
use App\Media\MediaProcessor;
use App\Security\SplitToken;
use App\Tests\Module;
use DI\FactoryInterface;
use FunctionalTester;
use Mockery;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

abstract class CestAbstract
{
    protected const string TEST_SONG_PATH = '/var/azuracast/www/resources/error.mp3';

    protected ContainerInterface $di;

    protected Environment $environment;

    protected SettingsRepository $settingsRepo;

    protected StationRepository $stationRepo;

    protected ReloadableEntityManagerInterface $em;

    protected string $login_username = 'azuracast@azuracast.com';
    protected string $login_password = 'AzuraCastFunctionalTests!';

    protected ?string $login_api_key = null;

    /**
     * @var array<string, string>
     */
    private static array $passwordHashes = [];

    private ?Station $test_station = null;

    protected function _inject(Module $testsModule): void
    {
        $this->di = $testsModule->container;
        $this->em = $testsModule->em;

        $this->settingsRepo = $this->di->get(SettingsRepository::class);
        $this->stationRepo = $this->di->get(StationRepository::class);
        $this->environment = $this->di->get(Environment::class);
    }

    public function _after(FunctionalTester $I): void
    {
        $this->em->clear();

        if (null !== $this->test_station) {
            $I->sendDelete('/api/admin/station/' . $this->test_station->id);

            $this->em->clear();
        }
    }

    protected function setupIncomplete(FunctionalTester $I): void
    {
        $I->wantTo('Start with an incomplete setup.');

        $this->_cleanTables(includeStations: true);

        $settings = $this->settingsRepo->readSettings();
        $settings->setup_complete_time = 0;

        $this->settingsRepo->writeSettings($settings);
    }

    protected function setupComplete(FunctionalTester $I): void
    {
        $this->_cleanTables();

        /* Walk through the steps of completing setup automatically. */

        $this->setupCompleteUser($I);
        $this->setupCompleteStations($I);
        $this->setupCompleteSettings($I);
    }

    protected function setupCompleteUser(FunctionalTester $I): void
    {
        // Create administrator account.
        $role = new Role();
        $role->name = 'Super Administrator';
        $this->em->persist($role);

        $rha = new RolePermission($role, null, GlobalPermissions::All);
        $this->em->persist($rha);

        // Create user account.
        $user = new User();
        $user->name = 'AzuraCast Test User';
        $user->email = $this->login_username;
        $this->setUserPassword($user, $this->login_password);
        $user->roles->add($role);
        $user->locale = 'en_US.UTF-8';

        $this->em->persist($user);

        // Create API key
        $key = SplitToken::generate();

        $apiKey = new ApiKey($user, $key, 'Test Suite');

        $this->em->persist($apiKey);
        $this->em->flush();

        $this->login_api_key = (string)$key;
        $I->amBearerAuthenticated($this->login_api_key);

        $this->di->get(Acl::class)->reload();
    }

    private function setUserPassword(User $user, string $password): void
    {
        $passwordProperty = new ReflectionProperty(User::class, 'auth_password');

        if (isset(self::$passwordHashes[$password])) {
            $passwordProperty->setRawValue($user, self::$passwordHashes[$password]);
            return;
        }

        $user->setNewPassword($password);
        self::$passwordHashes[$password] = $passwordProperty->getRawValue($user);
    }

    protected function setupCompleteStations(FunctionalTester $I): void
    {
        $I->sendPost(
            '/api/admin/stations',
            [
                'name' => 'Functional Test Radio',
                'description' => 'Test radio station.',
            ]
        );

        $stationId = $I->grabDataFromResponseByJsonPath('$.id');
        $this->test_station = $this->em->find(Station::class, $stationId[0]);
    }

    protected function setupCompleteSettings(FunctionalTester $I): void
    {
        $I->sendPut(
            '/api/admin/settings/' . Settings::GROUP_GENERAL,
            [
                'base_url' => 'http://localhost',
            ]
        );
    }

    protected function getTestStation(): Station
    {
        if ($this->test_station instanceof Station) {
            return $this->em->refetch($this->test_station);
        }

        throw new RuntimeException('Test station is not established.');
    }

    protected function uploadTestSong(string $destPath = 'test.mp3'): StationMedia
    {
        $testStation = $this->getTestStation();

        $storageLocation = $testStation->media_storage_location;

        $storageLocationRepo = $this->di->get(StorageLocationRepository::class);
        $storageFs = $storageLocationRepo->getAdapter($storageLocation)->getFilesystem();

        $storageFs->upload(self::TEST_SONG_PATH, $destPath);

        /** @var MediaProcessor $mediaProcessor */
        $mediaProcessor = $this->di->get(MediaProcessor::class);

        $media = $mediaProcessor->process($storageLocation, $destPath);
        if ($media === null) {
            throw new RuntimeException('Failed to process the test song.');
        }

        return $media;
    }

    protected function withMediaStorageUnmounted(callable $callback): void
    {
        $mediaPath = $this->getTestStation()->media_storage_location->getFilteredPath();
        $unmountedPath = "{$mediaPath}.unmounted";

        $filesystem = new Filesystem();
        $filesystem->rename($mediaPath, $unmountedPath);

        try {
            $callback();
        } finally {
            $filesystem->remove($mediaPath);
            $filesystem->rename($unmountedPath, $mediaPath);
        }
    }

    protected function getMediaStorageAdapter(): ExtendedAdapterInterface
    {
        return $this->di->get(StorageLocationRepository::class)
            ->getAdapter($this->getTestStation()->media_storage_location)
            ->getFilesystem()
            ->getAdapter();
    }

    /**
     * @template T of object
     * @param class-string<T> $className
     *
     * @return T
     */
    protected function makeWithMediaStorageAdapter(string $className, ExtendedAdapterInterface $adapter): object
    {
        $storageLocationAdapter = Mockery::mock(StorageLocationAdapterInterface::class);
        $storageLocationAdapter->allows('getFilesystem')->andReturn(new RemoteFilesystem($adapter));

        $storageLocationRepo = Mockery::mock(StorageLocationRepository::class);
        $storageLocationRepo->allows('getAdapter')->andReturn($storageLocationAdapter);

        return $this->di->get(FactoryInterface::class)->make(
            $className,
            ['storageLocationRepo' => $storageLocationRepo]
        );
    }

    protected function countMediaWithPath(string $path): int
    {
        return $this->em->getRepository(StationMedia::class)->count([
            'storage_location' => $this->getTestStation()->media_storage_location,
            'path' => $path,
        ]);
    }

    /**
     * @return string A temporary copy, as an upload removes its local file
     */
    protected function copyForUpload(string $sourcePath): string
    {
        $localPath = $this->getTestStation()->getRadioTempDir() . '/' . basename($sourcePath);
        new Filesystem()->copy($sourcePath, $localPath);

        return $localPath;
    }

    /**
     * Stations are excluded from cleanup by default.
     * Deleting all stations would slow down every test on long-running dev databases.
     */
    protected function _cleanTables(bool $includeStations = false): void
    {
        $cleanTables = [
            User::class,
            Role::class,
            Settings::class,
        ];

        if ($includeStations) {
            $cleanTables[] = Station::class;
        }

        foreach ($cleanTables as $cleanTable) {
            $this->em->createQuery('DELETE FROM ' . $cleanTable . ' t')->execute();
        }

        $this->em->clear();
    }

    protected function login(FunctionalTester $I): void
    {
        $this->setupComplete($I);

        $I->amOnPage('/');
        $I->seeInCurrentUrl('/login');

        $I->sendPost('/login', [
            'username' => $this->login_username,
            'password' => $this->login_password,
        ]);

        $I->amOnPage('/');
        $I->seeInCurrentUrl('/dashboard');
    }

    protected function testCrudApi(
        FunctionalTester $I,
        string $listUrl,
        array $createJson = [],
        array $editJson = []
    ): void {
        // Use JSON to send like browsers, Codeception would use form data otherwise
        $I->haveHttpHeader('Content-Type', 'application/json');

        // Create new record
        $I->sendPOST($listUrl, $createJson);

        $I->seeResponseCodeIs(200);

        $newRecord = $I->grabDataFromResponseByJsonPath('$.links.self');
        $newRecordSelfLink = $newRecord[0];

        // Get single record.
        $I->sendGET($newRecordSelfLink);

        $I->seeResponseContainsJson($createJson);

        // Modify record.
        $I->sendPUT($newRecordSelfLink, $editJson);

        // List all records.
        $I->sendGET($newRecordSelfLink);

        $I->seeResponseContainsJson($editJson);

        // Delete Record
        $I->sendDELETE($newRecordSelfLink);

        $I->sendGET($newRecordSelfLink);
        $I->seeResponseCodeIs(404);
    }
}
