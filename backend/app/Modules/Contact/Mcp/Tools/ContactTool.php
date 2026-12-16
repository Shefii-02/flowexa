<?php

namespace App\Modules\Contact\Mcp\Tools;

use App\Mcp\Concerns\TranslatesModuleErrors;
use App\Mcp\TeamzoTool;
use App\Models\Contact;

/** Shared by the contact tools: the CRM module and the shape of a contact. */
abstract class ContactTool extends TeamzoTool
{
    use TranslatesModuleErrors;

    protected ?string $module = 'crm';

    protected function shape(Contact $c): array
    {
        return [
            'id'         => $c->id,
            'name'       => $c->name,
            'phone'      => $c->phone,
            'email'      => $c->email,
            'opted_in'   => (bool) $c->opted_in,
            'source'     => $c->source,
            'created_at' => $c->created_at?->toIso8601String(),
            'url'        => $this->portalUrl('/crm/contacts?search=' . rawurlencode((string) $c->phone)),
        ];
    }
}
