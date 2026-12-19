# Laravel Process Approval
[![Latest Version on Packagist](https://img.shields.io/packagist/v/ringlesoft/laravel-process-approval.svg)](https://packagist.org/packages/ringlesoft/laravel-process-approval)
[![Total Downloads](https://img.shields.io/packagist/dt/ringlesoft/laravel-process-approval.svg)](https://packagist.org/packages/ringlesoft/laravel-process-approval)
[![PHP Version Require](https://poser.pugx.org/ringlesoft/laravel-process-approval/require/php)](https://packagist.org/ringlesoft/laravel-process-approval)
[![Dependents](https://poser.pugx.org/ringlesoft/laravel-process-approval/dependents)](https://packagist.org/packages/ringlesoft/laravel-process-approval)
***
## Introduction

This package enables multi-level approval workflows for Eloquent models in your Laravel application. If you have models
that require review and approval from multiple approvers before execution, this package provides a flexible approval
process to meet that need.
> Laravel 10.0 or later

The package relies on an existing `Role` management. This can be a custom role management or another package such as
Spatie's `laravel permissions`.

<img src="https://ringlesoft.com/images/packages/approvals2.png" alt="Approvals Screenshot" />

## Installation

#### 1. Install Using composer:

```bash
composer require ringlesoft/laravel-process-approval
```

#### 2. Publish Files (Optional)

This package provides publishable files that include configuration, migrations and views. You can publish these files
using the following command:

```bash
php artisan vendor:publish --provider="RingleSoft\LaravelProcessApproval\LaravelProcessApprovalServiceProvider" 
```

You can publish specific files by providing the ```--tag``` option within the publish command. Available options
are ```approvals-migrations```, ```approvals-migrations-uuids```, ```approvals-config```, ```approvals-views```, ```approvals-translations```. <br> For example:

```bash
php artisan vendor:publish --provider="RingleSoft\LaravelProcessApproval\LaravelProcessApprovalServiceProvider" --tag="approvals-migrations" 
```
> **Note:** If you run `php artisan process-approval:install`, it will publish the selected migration set for you (bigint by default, UUIDs with `--uuids`).


#### UUID Support (Optional)

This package supports UUID primary keys for all package tables and UUID-based polymorphic relations.

If you want to use UUIDs, it is recommended to use the `install` command (this publishes the correct migrations and updates
the published config):

```bash
php artisan process-approval:install --uuids
```

If you need to overwrite already published files, you can pass `--force`:

```bash
php artisan process-approval:install --uuids --force
```

If you prefer to publish migrations manually, a UUID migration tag is also available:

```bash
php artisan vendor:publish --provider="RingleSoft\LaravelProcessApproval\LaravelProcessApprovalServiceProvider" --tag="approvals-migrations-uuids"
```

> **Note**: If you manually publish migrations, make sure you set `load_migrations` in the config file to `false` to avoid running migrations twice. Running `process-approval:install` will set this variable to `false` for you.

#### 3. Run migration:

The package comes with a set of migration files. Run artisan migrate command before you start using the package.

```bash
php artisan migrate
```

#### 4. Create Approval flows and Steps

The package relies on Approval flows and steps on your default database. This is to enable multiple approval flows
within the system. You can
implement your own way of creating and managing the flows. However, there are available command-line functions to help
you get started easily.

##### i. Creating a new flow

To create a new flow, Run the following command on your terminal.

```bash
 php artisan process-approval:flow add FundRequest
```

#### ii. Creating a step for the flow

```bash
php artisan process-approval:step add  
```

This will show a list of available Flows. Select the flow yow want to add steps to and then select the role and approval
action.

#### iii. Deleting a flow

```bash
php artisan process-approval:flow remove  
```

This will show a list of available flows. Select the step you want to delete and hit enter.

#### iv. Deleting a step

```bash
php artisan process-approval:step remove  
```

This will show a list of available steps. Select the step you want to delete and hit enter.

#### v. Listing all flows

```bash
php artisan process-approval:flow list  
```

This will show a list of all available flows and steps

#### vi. Creating flows for a group (optional)

A model can have different approval steps depending on a condition (see [Flow Groups](#flow-groups)). To create a flow for a group, pass the `--group` option:

```bash
php artisan process-approval:flow add FundRequest --group=high-value
```

## Usage

#### 1. Implement `ApprovableModel` on your approvable model

```php
class FundRequest extends Model implements ApprovableModel
{

   // Your model content

}
```

#### 2. Apply the  `Approvable` trait to the model

```php
class FundRequest extends Model implements ApprovableModel
{
    use \RingleSoft\LaravelProcessApproval\Traits\Approvable;
   // Your model content

}
```

#### 3. Implement the `onApprovalCompleted()` method.

This package relies on one callback method in your model to commit the last approval and mark the approval process as
completed. You should implement this method and return `true` to finalize the approval or `false` to roll back the last
approval. This is useful in the case of performing specific tasks when the approval procedure is completed.

```php
class FundRequest extends Model implements ApprovableModel
{
    use \RingleSoft\LaravelProcessApproval\Traits\Approvable;
   // Your model content
   
    public function onApprovalCompleted(ProcessApproval $approval): bool
    {
        // Write logic to be executed when the approval process is completed
        return true;
    }
}
```

#### 4. Place the `<x-ringlesoft-approval-actions>` component on the show page of your model and provide the model instance using the `model` parameter.

```php
    <x-ringlesoft-approval-actions :model="$fundRequest" />
```

Currently, the UI is implemented using `tailwind`, `bootstrap` or vanilla `css`.
You can switch between the frameworks by modifying the `css_library` setting in the configuration file. Additionally, you have
the option to publish the views and customize them to meet your specific requirements.

## Configuration

You can publish the configuration file of this package, `process_approval.php`, and modify the variables to align with
your specific requirements. If you wish to publish the files, use the following command:

```bash
php artisan vendor:publish --provider="RingleSoft\LaravelProcessApproval\LaravelProcessApprovalServiceProvider" --tag="approvals-config"
```

### Configurable parameters

- `roles_model` - Specify the full class name of the model related to roles table. (default is Spatie's laravel-permissions  (`Spatie\Permissions\Models\Role`))
- `role_resolver` - Specify the class that resolves the role applicable to an approval step (see [Custom Role Resolver](#custom-role-resolver)). (default is `RingleSoft\LaravelProcessApproval\Resolvers\DefaultRoleResolver`).
- `user_resolver` - Specify the class that resolves the user acting on approvals (see [Custom User Resolver](#custom-user-resolver)). (default is `RingleSoft\LaravelProcessApproval\Resolvers\DefaultUserResolver`).
- `users_model` - Specify the model that represents the authenticated users. (default is `App\Models\User`).
- `models_path` - Specify the default namespace for models in your application. (default is `App\Models`).
- `approval_controller_middlewares` - Specify any middlewares you want to apply to the ApprovalController. (Normally it
  should be  `['auth']`).
- `css_library` - Specify the css library for styling the UI component (bootstrap/tailwind). (default
  is `Tailwind CSS`).
- `multi_tenancy_field` - Specify the multi-tenancy field in the users table. (default is `tenant_id`)
- `use_uuids` - Enable UUID support for all package tables and UUID-based polymorphic relations (recommended for fresh installs).
- `load_migrations` - If true, the package auto-loads vendor migrations. If you publish migrations into your app, make sure set this to `false`.

### Custom Role Resolver

Every approval step is assigned a role. The role resolver decides which role applies to a step, whether a user holds
it, and which users hold it. It is used by `canBeApprovedBy()`, `getNextApprovers()` and the `approve()`, `reject()`,
`return()` and `discard()` actions, which throw `UnauthorizedApproverException` when the user doesn't hold the role.

The default resolver uses Spatie's `hasRole()` and `role()` scope. To customize it, extend `DefaultRoleResolver` (or
implement `RingleSoft\LaravelProcessApproval\Contracts\RoleResolver`) and register it in the config:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use RingleSoft\LaravelProcessApproval\Contracts\ApprovableModel;
use RingleSoft\LaravelProcessApproval\Models\ProcessApprovalFlowStep;
use RingleSoft\LaravelProcessApproval\Resolvers\DefaultRoleResolver;

class DepartmentRoleResolver extends DefaultRoleResolver
{
    public function userHasRole(?Authenticatable $user, ProcessApprovalFlowStep $step, ApprovableModel $model): bool
    {
        return parent::userHasRole($user, $step, $model) && $user->department_id === $model->department_id;
    }
}
```

```php
// config/process_approval.php
'role_resolver' => \App\Approvals\DepartmentRoleResolver::class,
```

### Custom User Resolver

The user resolver decides who is acting when a model is submitted, approved, rejected, returned or discarded. It is used
by the approval routes, by the model's action methods when no `$user` is passed, and by the approval actions component.
The default resolver returns the authenticated user. Requests to the approval routes without a user get a `401`
response, so it's recommended to set `approval_controller_middlewares` to `['auth']`.

To customize it (e.g. to use a specific guard), extend `DefaultUserResolver` (or implement
`RingleSoft\LaravelProcessApproval\Contracts\UserResolver`) and register it in the config:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use RingleSoft\LaravelProcessApproval\Resolvers\DefaultUserResolver;

class AdminUserResolver extends DefaultUserResolver
{
    public function resolve(Request|null $request = null): Authenticatable|null
    {
        return auth('admin')->user();
    }
}
```

```php
// config/process_approval.php
'user_resolver' => \App\Approvals\AdminUserResolver::class,
```

> **Warning:** The resolved user is trusted as the actor. Never return a user taken from request input (such as a
> `user_id` field) unless you have authorized the authenticated user to act on their behalf.

### Model Submitting

By default, the model becomes ready for approval when it is marked as "submitted". This provides the opportunity for
editing and other actions on the model before the approval procedure commences. This feature is particularly useful if
you wish to keep newly created models hidden from approvers until the creator submits them.

If you want the model to be auto-submitted upon creation, you can add the following property to the model:

```php
public bool $autoSubmit = true;
```

Or define the method `enableAutoSubmit(): bool` in your model <strong>(Recommended)</strong>.

```php
public function enableAutoSubmit(): bool
{
    // Your logic here
    return true;
}
```

Otherwise, the package will show a submit button on the show page of the model to enable the creator to submit the
model.

### Bypassing Approval Process

If you want to bypass the approval process for a particular model instance, you can define the method `bypassApprovalProcess(): bool` in your model and return `true`.

```php
public function bypassApprovalProcess(): bool
{
    // Your logic here
    return true;
}
````

### Pausing Approval process

Sometimes you may wish to interrupt the approval procedure by adding your own actions before continuing with approvals.
You can pause approvals by adding a `pauseApprovals(): mixed` method to your Approvable Model.

```php
public function pauseApprovals() {
    // Your logic here
    return true;
}
```

If this method returns true, the approval actions UI will disappear, and you will be able to implement your other
logics.
If the method returns `'ONLY_ACTIONS'` the existing approvals will be displayed but approval actions will be hidden and
disabled.

### Approval Signatures

If you want to use signatures for users, add the `getSignature()` method to your User model and make it return the
signature of the user as image url.

```php
Class User extends Model {
    ...
    
    public function getSignature(){
        return $this->signature_path; // Return the path to user's signature
    }
}
```

If not specified, the package will display `check` icon for approval and `times` icon for rejection.

### Approval Summary

If you want to display a summary of the approval process (normally when listing the models) you can use
the `<x-ringlesoft-approval-status-summary>` component.
This component returns html code with icons representing every approval step: `check` icon representing `Approved`, `times`
icon representing `Rejected` or `Discarded` and `exclamation` icon representing `Pending`.

## Events

The package dispatches events during different stages of the approval workflow to allow hooking into the process.

- `ProcessSubmittedEvent` - Dispatched when a new approvable model is submitted.
- `ProcessApprovedEvent` - Dispatched when an approvable model is approved by an approver.
- `ProcessRejectedEvent` - Dispatched when an approvable model is rejected by an approver.
- `ProcessReturnedEvent` - Dispatched when an approvable model is returned back to the previous step by an approver.
- `ProcessDiscardedEvent` - Dispatched when an approvable model is discarded by an approver.
- `ProcessApprovalCompletedEvent` - Dispatched when the full approval workflow is completed (approved or discarded).
- `ApprovalNotificationEvent` - Dispatched during approval actions with a notification message about what happened.

### Showing Notifications

To display approval notifications, subscribe to the `ApprovalNotificationEvent` event.

#### 1. Create a Listener:

Generate a listener for the event using artisan command:

```bash
php artisan make:listener ApprovalNotificationListener --event=\\RingleSoft\\LaravelProcessApproval\\Events\\ApprovalNotificationEvent
```

#### 2. Implement Listener Logic:
Inside the generated ApprovalNotificationListener class, implement the logic within the `handle()` method. 
This method will execute whenever the ApprovalNotificationEvent event is triggered. Customize the notification content and delivery method as per your application's requirements.

Example listener implementation:

```php
class ApprovalNotificationListener
{
    ...
    /**
     * Handle the event.
     */
    public function handle(ApprovalNotificationEvent $event): void
    {
        session()->flash('success', $event->message);
    }
}
```

#### 3. Register Listener:
Register the listener in your `EventServiceProvider` class to link the `ApprovalNotificationEvent` event with your `ApprovalNotificationListener`:

```php
protected $listen = [
    ApprovalNotificationEvent::class => [
        ApprovalNotificationListener::class,
    ],
];
```
Use your own approach to display notification from `session()`


### Notifying Approvers
To notify approvers when a document is awaiting their approval, you can subscribe to the `ProcessSubmittedEvent` and `ProcessApprovedEvent` events and send notifications to them.

Here is an example of how to send notifications to the next approvers within the `ProcessSubmittedListener` listener:
```php
    public function handle(ProcessSubmittedEvent $event): void
    {
        $nextApprovers = $event->approvable->getNextApprovers();
        foreach ($nextApprovers as $nextApprover) {
            $nextApprover->notify(new AwaitingApprovalNotification($event->approvable));
        }
    }
```


## Helper Methods

This package adds multiple helper methods to the approvable models. These include:

### Filters

- `approved()` [Static]: This returns a builder that filters the model entries that are only approved (
  returns `Illuminate\Database\Eloquent\Builder`)
  Example:
    ```php
        FundRequest::approved()->get();
    ```
- `rejected()` [Static]:This returns a builder that filters the model entries that are only rejected (
  returns `Illuminate\Database\Eloquent\Builder`)
  Example:
    ```php
        FundRequest::rejected()->get();
    ```
- `discarded()` [Static]:This returns a builder that filters the model entries that are only discarded (
  returns `Illuminate\Database\Eloquent\Builder`)
  Example:
    ```php
        FundRequest::discarded()->get();
    ```
- `returned()` [Static]:This returns a builder that filters the model entries that are only returned (
  returns `Illuminate\Database\Eloquent\Builder`)
  Example:
    ```php
        FundRequest::returned()->get();
    ```

- `submitted()` [Static]:This returns a builder that filters the model entries that are only submitted (
  returns `Illuminate\Database\Eloquent\Builder`)
  Example:
    ```php
        FundRequest::submitted()->get();
    ```
  
### Actions
- `submit([user: Authenticatable|null = null]): bool|RedirectResponse|ProcessApproval`: Submits the model
- `approve([comment = null], [user: Authenticatable|null = null]): bool|RedirectResponse|ProcessApproval`: Approves the
  model
- `reject([comment = null], [user: Authenticatable|null = null]): bool|ProcessApproval`: Rejects the model
- `return([comment = null], [user: Authenticatable|null = null]): bool|ProcessApproval`: Returns the model to the previous step
- `discard([comment = null], [user: Authenticatable|null = null]): bool|ProcessApproval`: Discards the model


### Misc
- `isApprovalCompleted(): bool`: Checks if the approval process for the model is completed
- `isSubmitted(): bool`: Checks if the model has been submitted
- `isRejected(): bool`: Checks if the model has been rejected
- `isDiscarded(): bool`: Checks if the model has been discarded
- `isReturned(): bool`: Checks if the model has been returned back to the previous step
- `nextApprovalStep(): null|ProcessApprovalFlowStep`: Returns the next approval step for the model
- `previousApprovalStep(): null|ProcessApprovalFlowStep`: Returns the previous approval step for the model
- `canBeApprovedBy(user: Authenticatable|null): bool|null`: Checks if the model can currently be approved by the
  specified user.
- `onApprovalCompleted(approval: ProcessApproval): bool`: A callback method to be called when the approval process is
  completed.
  This method must be implemented and must return true for the last approval to be successful. Otherwise, the last
  approval will be rolled back.
- `getNextApprovers(): Collection`: Returns a list of users that are capable of approving the model at its current step.
- `approvalFlowGroup(): ?string`: Override this method to choose the [flow group](#flow-groups) of a record. Returns `null` (the default flow) unless overridden.
- `refreshApprovalSteps(): bool`: Re-evaluates the flow group of a record that is not yet submitted and rebuilds its steps. See [Flow Groups](#flow-groups).

#### Relations
- `approvals(): morphMany` - Returns all approvals of the model
- `lastApproval(): morphOne` - Returns the last approval (`Models\ProcessApproval`) of the model
- `approvalStatus(): morphOne` - Returns the status object (`Models\ProcessApprovalStatus`) of the model

## Seeding
If you want to seed your approval flows to the database, this package provides a static method `makeApprovable(): bool` to create a new approval flow for a model. 
This method can be used to seed the database with the necessary approval flows and steps for a model. 

The method accepts three parameters:


- `$steps`: An array defining the roles to be used as approval steps.
- `$name`: (optional) The name of the approval flow.
- `$group`: (optional) The [group](#flow-groups) of the approval flow. Leave empty for the default flow.

#### Basic usage:
When the first parameter is a flat array of integers, the method creates a new approval flow with the array items as `role_id` and sets `ApprovalTypeEnum::APPROVE` as the default action for each step.
```php
    FundRequest::makeApprovable([1,2,3]);
```
#### Advanced usage:

When the first parameter is an associative array of `[int => ApprovalTypeEnum, ...]`, the method creates a new approval flow with the array keys (`int`) as `role_id` and the values (`ApprovalTypeEnum`) as the corresponding action.
```php
    FundRequest::makeApprovable([
        1 => ApprovalTypeEnum::APPROVE,
        3 => ApprovalTypeEnum::CHECK
    ]);
```
#### Complex usage:
When the first parameter is an array of arrays, the method creates a new approval flow with steps that accepts `[role_id => int, action => ApprovalTypeEnum]` from the sub-arrays. 
```php
    FundRequest::makeApprovable([
                [
                    'role_id' => 2,
                    'action' => ApprovalTypeEnum::CHECK->value
                ],
                [
                    'role_id' => 1,
                    'action' => ApprovalTypeEnum::CHECK->value
                ],
                [
                    'role_id' => 1,
                    'action' => ApprovalTypeEnum::APPROVE->value
                ]
            ]
        );
```
This option enables you to create a flow with multiple steps for the same role, each step having a different action or occurrence.
> **Note:** If you are using the Laravel's DatabaseSeeder, make sure to remove the `use WithoutModelEvents;` to be able to use the `makeApprovable()` method.

## Flow Groups
By default, a model has one approval flow, and every record of that model goes through the same steps.
When different records of the same model need different steps (for example, requests above a certain amount need extra approvers),
you can create several flows for the model, each identified by a `group`, and let the model choose the group of each record.

#### 1. Create the flows
The flow without a group is the default flow of the model. Create additional flows by giving them a group:

```bash
php artisan process-approval:flow add FundRequest                      # default flow
php artisan process-approval:flow add FundRequest --group=high-value   # flow for the "high-value" group
```
Or from code (seeders):
```php
FundRequest::makeApprovable([1, 2], group: null);          // default flow
FundRequest::makeApprovable([1, 2, 5], group: 'high-value');

// or through the service
ProcessApproval::createFlow('Fund Request (high-value)', FundRequest::class, 'high-value');
```
Then add steps to each flow as usual (`process-approval:step add`).
A model can have only one flow per group (and one default flow). Groups are compared as given (after trimming), so keep the casing consistent.

#### 2. Choose the group of a record
Override `approvalFlowGroup()` in your model and return the group of the flow the record should follow:

```php
class FundRequest extends Model implements ApprovableModel
{
    use Approvable;

    public function approvalFlowGroup(): ?string
    {
        return $this->amount >= 10_000 ? 'high-value' : null;
    }
}
```

- The group is resolved when the record is created, and the steps are then fixed for that record (like they are for models without groups).
  Changing the flows later does not affect records that were already created.
- If no flow exists for the returned group, the record follows the default flow. A group flow that exists but has no steps is respected, and the record does not require approval.
- Models that don't override `approvalFlowGroup()` always use the default flow and are not affected by flows with a group.

#### 3. When the group changes before submission
If the values `approvalFlowGroup()` depends on are edited after the record was created (for example, the amount), call `refreshApprovalSteps()` to rebuild the steps:

```php
$fundRequest->update(['amount' => 25_000]);
$fundRequest->refreshApprovalSteps(); // true when the steps were rebuilt
```
It only works for records that are not yet submitted and have no approval history. Otherwise, it returns `false` and does nothing.

#### 4. Other helpers
- `FundRequest::approvalFlow('high-value')` returns the flow of a group (without an argument, it returns the default flow).
- `FundRequest::requiresApproval('high-value')` checks if a group requires approval (falls back to the default flow when the group has no flow).

> **Upgrading:** Flow groups need a new migration (`6_add_group_to_process_approval_flows_table`). Run `php artisan migrate`, and publish the migrations again (`--tag=approvals-migrations` or `--tag=approvals-migrations-uuids`) if you published them.
> Existing flows become the default flows. Until the migration runs, groups are disabled and the package works as before (a warning is logged).

## Multi-Tenancy
This package supports multi-tenancy by configuring a column in the users table. You can specify the column name using the `multi_tenancy_field` configuration option. 
When the logged-in user is has the `tenant_id` field set, the package will use that value to filter the approval steps.
With this you can have one approval flow with different steps for different tenants.

## Testing
To test this package, switch to the `tests` branch and run `composer install` to install the dependencies and `vendor/bin/testbench package:test` to run the tests.

## Contributing
You are welcome to contribute to this package. Please fork the repository and create a pull request.

## License

Laravel Process Approval is open-source software released under the MIT License.

## Support
- [Buy me a Coffee](https://www.buymeacoffee.com/ringunger)
- [Github Sponsors](https://github.com/sponsors/ringlesoft)

## Contacts

Follow me on <a href="https://x.com/ringunger">X</a>: <a href="https://x.com/ringunger">@ringunger</a><br>
Email me: <a href="mailto:ringunger@gmail.com">ringunger@gmail.com</a><br>
Website: [https://ringlesoft.com](https://ringlesoft.com/packages/laravel-process-approval)
