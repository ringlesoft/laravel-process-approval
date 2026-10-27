<?php

namespace RingleSoft\LaravelProcessApproval\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\Concerns\InteractsWithViews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\Concerns\WithWorkbench;
use RingleSoft\LaravelProcessApproval\Contracts\ApprovableModel;
use RingleSoft\LaravelProcessApproval\LaravelProcessApprovalServiceProvider;
use Illuminate\Contracts\Config\Repository;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\DatabaseSeeder;
use function Orchestra\Testbench\workbench_path;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

#[WithMigration]
class TestCase extends OrchestraTestCase
{
    use WithWorkbench;
    use InteractsWithViews;
//    use RefreshDatabase;


    protected function setUp(): void
    {
        parent::setUp();
        $migrationsPath = config('process_approval.use_uuids', false)
            ? __DIR__ . '/../database/migrations_uuid'
            : __DIR__ . '/../database/migrations';
        $this->loadMigrationsFrom($migrationsPath);
        (new DatabaseSeeder())->run();
    }


    /**
     * @param Application $app
     * @return string[]
     */
    protected function getPackageProviders($app): array
    {
        return [LaravelProcessApprovalServiceProvider::class];
    }


    protected function getPackageAliases($app): array
    {
        return [
            'ProcessApproval' => \RingleSoft\LaravelProcessApproval\Facades\ProcessApproval::class,
        ];
    }

    /**
     * Define environment setup.
     *
     * @param Application $app
     * @return void
     */
    protected function defineEnvironment($app): void
    {
        // Setup default database to use sqlite :memory:
        tap($app['config'], static function (Repository $config) {
            $config->set('database.default', 'testbench');
            $config->set('database.connections.testbench', [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ]);
            $config->set('process_approval.users_model', User::class);
            // Required by the `web` middleware (cookie encryption) used by the approval routes
            $config->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));

            //

        });
    }
    protected function getEnvironmentSetUp($app): void
    {
        // Load the permission.php configuration file
        $permissionConfig = require workbench_path('config/permission.php');
        $app['config']->set('permission', $permissionConfig);
    }
    // Load Spatie Permission configuration


    public function login($multiUser = false): void
    {
        if(!Auth::check()){
            if($multiUser){
                User::createMultiple();
            } else {
                User::createSample();
            }
            Auth::login(User::find(1));
        }
    }

    /**
     * Log in a user holding the role of the model's next approval step
     * @param ApprovableModel $model
     * @return User
     */
    public function actingAsNextApprover(ApprovableModel $model): User
    {
        $roleId = $model->nextApprovalStep()->role_id;
        $user = User::query()->whereHas('roles', static fn($q) => $q->where('id', $roleId))->first();
        if (!$user) {
            $user = User::query()->create(['name' => "Approver $roleId", 'email' => "approver$roleId@test.com", 'password' => bcrypt('secret')]);
            $user->roles()->sync([$roleId]);
        }
        Auth::login($user);
        return $user;
    }
}
