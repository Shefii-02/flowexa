<?php

namespace App\Mcp\Tools\Generic;

use App\Mcp\Registry\PortalApi;
use App\Mcp\Registry\RemoteFile;
use App\Mcp\Registry\Resources;
use App\Mcp\TeamzoTool;
use App\Models\McpToolSetting;
use App\Models\User;
use App\Support\AccessGate;
use Laravel\Mcp\Response;

/**
 * Shared by the generic resource tools (list_items, get_item, create_item, update_item, delete_item, run_item_action).
 * One call = one registry operation: the gates here (resource known, feature switched on, connection scope, plan module) come first, then the
 * portal route itself runs through PortalApi with all of its own middleware, so the portal's permissions, plan limits and validation decide the rest.
 */
abstract class GenericTool extends TeamzoTool
{
    /** The generic tools are always listed; what a company may do is switched per resource feature (Settings → MCP Connection → Features). */
    protected bool $alwaysOn = true;

    private const MAX_ITEMS = 50;
    private const SECRET_KEY = '/(token|secret|password|passwd|api_?key|signing|authorization)/i';

    /**
     * @param string $op an op (list, get, create, update, delete) or an action name
     * @return array|Response the decoded portal answer, or a refusal for the AI app
     */
    protected function execute(User $user, string $resource, string $op, array $query = [], array $body = [], mixed $id = null, array $placeholders = [], array $fileLinks = []): array|Response
    {
        $r = Resources::get($resource);
        if (!$r) {
            return Response::error("Unknown resource \"{$resource}\". Call list_resources to see what is available.");
        }
        $def = $r['ops'][$op] ?? $r['actions'][$op] ?? null;
        if (!$def) {
            return Response::error("\"{$op}\" is not available for {$r['label']}. Call list_resources {\"resource\": \"{$resource}\"} to see what is.");
        }
        [$method, $path, $scope] = $def;
        $collection = ($def[3] ?? null) === 'collection' || !empty($r['singleton']) || !str_contains($path, '{id}');

        if (!McpToolSetting::isEnabled((int) $user->company_id, "{$resource}.{$op}")) {
            return Response::error(self::MSG_SWITCHED_OFF);
        }
        $grant = $this->grant();
        if (!$grant->hasScope("teamzo.{$scope}")) {
            return Response::error(match ($scope) { 'write' => self::MSG_NO_WRITE, 'send' => self::MSG_NO_SEND, 'delete' => self::MSG_NO_DELETE, default => self::MSG_NO_READ });
        }
        if (!empty($r['module']) && ($deny = AccessGate::module($user, $r['module']))) {
            return Response::error($deny['message']);
        }
        // fields that must never travel through an AI app (passwords, PINs): the portal has a proper flow for them
        foreach (($r['deny_input'] ?? []) as $bad) {
            if (array_key_exists($bad, array_change_key_case($body, CASE_LOWER))) {
                return Response::error("For safety, \"{$bad}\" cannot be set through the AI connector. Do it in the portal" . (isset($r['deny_hint']) ? ': ' . $r['deny_hint'] : '.'));
            }
        }
        if (!$collection) {
            if ($id === null || $id === '') {
                return $this->needsInput($user, $r, [['field' => 'id', 'problem' => "Which item should \"{$op}\" be done on?", 'from' => $resource]]);
            }
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $id)) {
                return Response::error("{$op} needs a valid item id.");
            }
            $path = str_replace('{id}', rawurlencode((string) $id), $path);
            // nobody widens (or removes) their OWN access through an AI app: a prompt hidden in a message must not be able to promote the person using it
            if (!empty($r['guard_self']) && $scope !== 'read') {
                $mine = $r['guard_self'] === 'role' ? $user->role_id : $user->id;
                if ((string) $id === (string) $mine) {
                    return Response::error('For safety, you cannot change your own ' . ($r['guard_self'] === 'role' ? 'role' : 'account or access') . ' through the AI connector. Ask another administrator, or do it in the portal.');
                }
            }
        }
        $url = Resources::url($r, $path);
        if (!empty($r['query'])) {   // a value the resource always carries, e.g. channel=facebook for Messenger
            if ($method === 'GET') { $query = $r['query'] + $query; }
            else { $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($r['query']); }
        }
        // extra placeholders ({parent}, {media} …) come from the `path` input, e.g. {"parent": 3} for the Instagram account
        foreach ($placeholders as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-z_]{1,20}$/', $k) || !is_scalar($v) || !preg_match('/^[A-Za-z0-9_.:@-]{1,120}$/', (string) $v)) {
                return Response::error("path.{$k} is not a valid value.");
            }
            $url = str_replace('{' . $k . '}', rawurlencode((string) $v), $url);
        }
        if (preg_match('/\{([a-z_]+)\}/', $url, $miss)) {
            $field = 'path.' . $miss[1];
            $from = $r['path_choices'][$miss[1]] ?? null;
            return $this->needsInput($user, $r, [['field' => $field, 'problem' => 'Needed: ' . ($r['path'][$miss[1]] ?? $miss[1]) . '.', 'from' => $from]]);
        }

        // files: a public https link per upload field, downloaded here and handed to the portal route as a normal upload
        $files = [];
        $temp = [];
        if ($fileLinks) {
            $allowed = $r['uploads'][$op] ?? null;
            if (!$allowed) {
                return Response::error("\"{$op}\" does not take a file.");
            }
            foreach ($fileLinks as $field => $link) {
                if (!in_array($field, $allowed, true) || !is_string($link)) {
                    return Response::error("\"{$op}\" takes the file field(s): " . implode(', ', $allowed) . '.');
                }
                [$file, $err] = RemoteFile::fetch($link, $user);
                if ($err) {
                    return Response::error($err);
                }
                $files[$field] = $file;
                $temp[] = $file->getPathname();
            }
        }
        try {
            [$status, $json] = PortalApi::call($user, $method, $url, $method === 'GET' ? $query : $body, $files);
        } finally {
            foreach ($temp as $t) { @unlink($t); }
        }
        if ($status === 422 && is_array($json['errors'] ?? null) && $json['errors']) {
            $fields = [];
            foreach (array_slice($json['errors'], 0, 8, true) as $field => $errs) {
                $root = explode('.', (string) $field)[0];
                $fields[] = ['field' => (string) $field, 'problem' => is_array($errs) ? (string) ($errs[0] ?? '') : (string) $errs, 'from' => $r['choices'][$root] ?? null];
            }
            return $this->needsInput($user, $r, $fields, array_keys($body));
        }
        if ($status >= 400) {
            return Response::error($this->refusal($status, $json));
        }

        return ['ok' => true, 'status' => $status, 'data' => $this->clean($json ?? [])];
    }

    /**
     * The answer when something is missing: not an error, but a list of exactly what to ask the person, with real choices where the value is
     * one of their own records (a template, a phone number, an account …). The AI app must ask, not guess.
     * @param array<int,array{field:string,problem:string,from:?string}> $fields
     * @param string[] $have the fields already given
     */
    private function needsInput(User $user, array $resource, array $fields, array $have = []): array
    {
        $out = [];
        foreach ($fields as $f) {
            $row = ['field' => $f['field'], 'problem' => $f['problem']];
            if (!empty($f['from']) && ($choices = $this->choicesFrom($user, (string) $f['from']))) { $row['choose_one_of'] = $choices; }
            $out[] = $row;
        }

        return [
            'needs_input' => true,
            'instruction' => 'Ask the person for these details in plain words. Do not guess or invent them. Where choose_one_of is given, show those options and let them pick. Then call the same tool again with everything filled in.',
            'fields' => $out,
            'already_given' => $have,
        ];
    }

    /** Up to 20 of the person's own records of one resource, as {id, name}, for a pick-list. Empty when it cannot be listed. */
    private function choicesFrom(User $user, string $resourceKey): array
    {
        $r = Resources::get($resourceKey);
        $list = $r['ops']['list'] ?? null;
        if (!$r || !$list || !McpToolSetting::isEnabled((int) $user->company_id, "{$resourceKey}.list") || !$this->grant()->hasScope('teamzo.read')) { return []; }
        if (!empty($r['module']) && AccessGate::module($user, $r['module'])) { return []; }
        $url = Resources::url($r, $list[1]);
        if (preg_match('/\{[a-z_]+\}/', $url)) { return []; }   // a nested list cannot be offered without its parent
        [$status, $json] = PortalApi::call($user, 'GET', $url, ($r['query'] ?? []) + ['per_page' => 20]);
        if ($status >= 400 || !is_array($json)) { return []; }
        $rows = $this->rowsOf($json);
        $out = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            if (!is_array($row) || !isset($row['id'])) { continue; }
            $name = null;
            foreach (['name', 'title', 'label', 'display_name', 'page_name', 'username', 'display_number', 'phone_number', 'phone', 'email'] as $k) {
                if (!empty($row[$k]) && is_scalar($row[$k])) { $name = (string) $row[$k]; break; }
            }
            $out[] = ['id' => $row['id'], 'name' => $name !== null ? mb_substr($name, 0, 80) : null];
        }

        return $out;
    }

    /** The list of records inside a portal answer, whatever it calls them (data, items, accounts, flows …). */
    private function rowsOf(array $json): array
    {
        if (array_is_list($json)) { return $json; }
        foreach (['data', 'items'] as $k) {
            if (isset($json[$k]) && is_array($json[$k])) { return array_is_list($json[$k]) ? $json[$k] : $this->rowsOf($json[$k]); }
        }
        foreach ($json as $v) {
            if (is_array($v) && $v && array_is_list($v) && is_array($v[0] ?? null)) { return $v; }
        }

        return [];
    }

    /** A sentence for a refused or failed portal call (the portal's own wording where it gave one). */
    private function refusal(int $status, ?array $json): string
    {
        $msg = is_string($json['message'] ?? null) ? $json['message'] : '';
        if ($status === 422 && is_array($json['errors'] ?? null)) {
            $lines = [];
            foreach ($json['errors'] as $field => $errs) { $lines[] = $field . ': ' . (is_array($errs) ? ($errs[0] ?? '') : $errs); if (count($lines) >= 6) break; }
            return trim(($msg !== '' ? $msg . ' ' : '') . implode(' · ', $lines));
        }

        return match (true) {
            $msg !== '' => $msg,
            $status === 403 => 'You do not have permission to do this in Teamzo.',
            $status === 404 => 'Not found.',
            $status === 402 => 'Not enough wallet balance or plan allowance for this.',
            default => "Teamzo could not do this (error {$status}).",
        };
    }

    /** Removes secrets and caps long lists, so a call never leaks a token or floods the AI app. */
    private function clean(array $data): array
    {
        $walk = function ($v) use (&$walk) {
            if (!is_array($v)) { return $v; }
            $out = [];
            foreach ($v as $k => $x) {
                if (is_string($k) && preg_match(self::SECRET_KEY, $k) && !preg_match('/(_at|_count|_expires|has_|is_)/i', $k)) { continue; }
                $out[$k] = $walk($x);
            }
            return $out;
        };
        $data = $walk($data);
        foreach (['data', 'items', 'responses', 'logs'] as $k) {
            if (isset($data[$k]) && is_array($data[$k]) && array_is_list($data[$k]) && count($data[$k]) > self::MAX_ITEMS) {
                $data['truncated'] = count($data[$k]) . ' items; showing ' . self::MAX_ITEMS . '. Narrow the filter or pass page / per_page in params.';
                $data[$k] = array_slice($data[$k], 0, self::MAX_ITEMS);
            }
        }

        return $data;
    }

    protected function summarize(array $result): ?string
    {
        return null;
    }
}
