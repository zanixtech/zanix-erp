<?php

namespace App\Console\Commands;

use App\Enums\OwnerRole;
use App\Models\OwnerUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

#[Signature('zanix:owner:create {--name=} {--email=} {--role=} {--password=}')]
#[Description('Create a Zanix staff account for the owner portal')]
class CreateOwnerUser extends Command
{
    public function handle(): int
    {
        $data = [
            'name' => $this->option('name') ?? text('Full name', required: true),
            'email' => $this->option('email') ?? text('Email', required: true),
            'role' => $this->option('role') ?? select('Role', array_column(OwnerRole::cases(), 'value')),
            'password' => $this->option('password') ?? password('Password (min. 12 characters)', required: true),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'max:140'],
            'email' => ['required', 'email', 'unique:central.owner_users,email'],
            'role' => ['required', 'in:'.implode(',', array_column(OwnerRole::cases(), 'value'))],
            'password' => ['required', 'min:12'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        $user = OwnerUser::create($data);

        $this->components->info("Owner portal user {$user->email} ({$user->role->value}) created.");

        return self::SUCCESS;
    }
}
