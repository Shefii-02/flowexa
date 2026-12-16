<?php

namespace App\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\User;
use App\Support\Entitlements;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/** Who the AI app is acting as: the signed-in user, their company, the scopes granted and the modules the company has. Cannot be switched off. */
class WhoAmI extends TeamzoTool
{
    protected string $name = 'whoami';

    protected string $description = 'Shows who you are acting as in Teamzo: the signed-in user and role, their company, what this connection may do (scopes) and which modules the company has. Call this first if unsure what is available.';

    protected bool $alwaysOn = true;

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): array
    {
        $company = $user->company;

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role?->name],
            'company' => ['id' => $company?->id, 'name' => $company?->name],
            'scopes' => array_values((array) $this->grant()->scopes),
            'modules' => array_values(Entitlements::forCompany($company)['modules']),
        ];
    }

    protected function summarize(array $result): ?string
    {
        return 'whoami';
    }
}
