<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive(false)]
class AssignConversation extends WaChatTool
{
    protected string $name = 'assign_conversation';

    protected string $description = 'Route a WhatsApp conversation to a staff member by assigning that customer\'s open lead to them. Company-wide action: only owners, admins and people who can see every lead may do it. The customer must already have a lead.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['wa_chat.chats.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->string()->description('Conversation id from list_conversations.')->required(),
            'user_id'         => $schema->integer()->description('The staff member (user id) to give the conversation to.')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        if ($deny = \App\Support\AccessGate::companyWide($user)) {
            return Response::error($deny['message']);
        }
        if (!$user->hasPermission('leads.manage')) {
            return Response::error('You need permission to manage leads to assign a conversation.');
        }
        $data = $request->validate([
            'conversation_id' => ['required', 'string', 'max:150', 'regex:' . self::CONVERSATION_ID],
            'user_id'         => ['required', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('company_id', (int) $user->company_id)],
        ]);
        [$sessionId, $chatId] = $this->splitConversationId($data['conversation_id']);
        $this->inbox()->visibleSession($user, $sessionId);   // not found for another company's / hidden number

        $digits = preg_replace('/\D+/', '', explode('@', $chatId)[0]);
        if (!\App\Support\WaChatId::isIndividual($chatId) || strlen($digits) < 7) {
            return Response::error('Only a one-to-one chat can be assigned, not a group.');
        }
        $contact = \App\Models\Contact::where('company_id', $user->company_id)->where('phone', 'like', '%' . substr($digits, -10))->first();
        $lead = $contact ? \App\Models\Lead::where('company_id', $user->company_id)->where('contact_id', $contact->id)->whereNotIn('stage', ['enrolled', 'lost'])->latest('id')->first() : null;
        if (!$lead) {
            return Response::error('This customer has no open lead yet, so there is nothing to assign. Create a lead for them first.');
        }
        $lead = app(\App\Modules\Lead\Services\LeadService::class)->assign((int) $lead->id, (int) $user->company_id, new \App\Modules\Lead\DTOs\AssignLeadDTO((int) $data['user_id']));

        return ['conversation_id' => $data['conversation_id'], 'lead_id' => $lead->id, 'assigned_to' => $lead->assignedTo ? ['id' => $lead->assignedTo->id, 'name' => $lead->assignedTo->name] : null];
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['lead_id']) ? "lead {$result['lead_id']} assigned" : null;
    }
}
