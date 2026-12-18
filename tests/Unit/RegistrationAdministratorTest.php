<?php

use App\Actions\Fortify\CreateNewUser;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

if (! defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__, 2).'/vendor/autoload.php');
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class RegistrationAdministratorTest extends TestCase
{
    private Container $previousContainer;

    private $previousFacade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $application = new Application(dirname(__DIR__, 2));
        $application->instance('config', new Repository);
        $hashManager = Mockery::mock(HashManager::class);
        $hashManager->shouldReceive('driver')->with('bcrypt')->andReturn(new BcryptHasher(['rounds' => 4]));
        $application->instance('hash', $hashManager);
        $validator = new Factory(new Translator(new ArrayLoader, 'en'), $application);
        $presence = Mockery::mock(PresenceVerifierInterface::class);
        $presence->shouldReceive('getCount')->andReturn(0);
        $validator->setPresenceVerifier($presence);
        $application->instance('validator', $validator);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($application);
        DB::swap(Mockery::mock(DatabaseManager::class));
    }

    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->previousFacade);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    public static function assignmentOutcomes(): array
    {
        return ['success' => [false], 'assignment failure' => [true]];
    }

    #[DataProvider('assignmentOutcomes')]
    public function test_registration_assigns_full_web_admin_inside_transaction(bool $assignmentFails): void
    {
        $user = Mockery::mock('alias:App\\Models\\User');
        $role = Mockery::mock('alias:Spatie\\Permission\\Models\\Role');
        $permission = Mockery::mock('alias:Spatie\\Permission\\Models\\Permission');
        $permissions = collect(['documents.view', 'users.manage', 'documents.authorise_preparers']);
        $permissionQuery = Mockery::mock();
        $permission->shouldReceive('where')->once()->with('guard_name', 'web')->andReturn($permissionQuery);
        $permissionQuery->shouldReceive('get')->once()->andReturn($permissions);
        $insideTransaction = false;
        DB::shouldReceive('transaction')->once()->andReturnUsing(function (Closure $callback) use (&$insideTransaction) {
            $insideTransaction = true;
            try {
                return $callback();
            } finally {
                $insideTransaction = false;
            }
        });
        $role->shouldReceive('firstOrCreate')->once()
            ->with(['name' => 'Super Administrator', 'guard_name' => 'web'])
            ->andReturnUsing(function () use ($role, &$insideTransaction) {
                self::assertTrue($insideTransaction);

                return $role;
            });
        $role->shouldReceive('syncPermissions')->once()->with($permissions);
        $user->shouldReceive('create')->once()->andReturnUsing(function (array $attributes) use ($user, &$insideTransaction) {
            self::assertTrue($insideTransaction);
            self::assertSame('Verified Employee', $attributes['name']);
            self::assertSame('verified@example.test', $attributes['email']);
            self::assertSame('ICT', $attributes['directorate']);
            self::assertTrue(password_verify('Password123!', $attributes['password']));

            return $user;
        });
        $assignment = $user->shouldReceive('assignRole')->once()->with($role);
        if ($assignmentFails) {
            $assignment->andThrow(new RuntimeException('Role assignment failed'));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Role assignment failed');
        } else {
            $assignment->andReturn($user);
        }

        $action = Mockery::mock(CreateNewUser::class)->makePartial();
        $action->shouldReceive('verifyZesco')->once()->andReturn([
            'name' => 'Verified Employee',
            'staff_email' => 'verified@example.test',
            'directorate' => 'ICT',
        ]);
        $created = $action->create([
            'man_no' => 'TEST17',
            'name' => 'Untrusted Name',
            'email' => 'untrusted@example.test',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'Originating Employee',
        ]);

        self::assertSame($user, $created);
        self::assertFalse($insideTransaction);
    }

    public static function unverifiedRequests(): array
    {
        return [
            'missing email' => [['man_no' => 'TEST17']],
            'missing man number' => [['name' => 'Unverified', 'email' => 'unverified@example.test', 'password' => 'Password123!', 'password_confirmation' => 'Password123!']],
        ];
    }

    #[DataProvider('unverifiedRequests')]
    public function test_employee_verification_failure_does_not_start_account_creation(array $input): void
    {
        DB::shouldReceive('transaction')->never();
        $this->expectException(ValidationException::class);

        (new CreateNewUser)->create($input);
    }
}
