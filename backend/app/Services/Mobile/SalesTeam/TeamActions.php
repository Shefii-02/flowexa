<?php

namespace App\Services\Mobile\SalesTeam;

/**
 * "Team actions": the things a team head can fix right now, each with how many items need it and the drill-down list that shows them.
 * Pure: it only arranges numbers the panel already counted. `needed` is true when there is something to do; the biggest problems come first.
 */
class TeamActions
{
    /**
     * @param array{unassigned:int, absent_staff_leads:int, absent_followups:int, overdue:int, pending:int} $c
     * @return list<array{key:string, label:string, count:int, needed:bool, severity:string, kind:string, list:string, action:?string}>
     */
    public static function build(array $c): array
    {
        $rows = [
            ['unassigned', 'Assign unassigned leads', (int) $c['unassigned'], 'high', 'unassigned', 'auto_assign'],
            ['absent_leads', 'Move leads of absent staff', (int) $c['absent_staff_leads'], 'high', 'absent_leads', 'reassign'],
            ['absent_followups', "Cover absent staff's follow-ups today", (int) $c['absent_followups'], 'high', 'followups', null],
            ['overdue', 'Chase missed follow-ups', (int) $c['overdue'], 'medium', 'overdue', null],
            ['pending', 'Contact new leads nobody has touched', (int) $c['pending'], 'medium', 'pending', null],
        ];

        $out = array_map(fn ($r) => [
            'key' => $r[0], 'label' => $r[1], 'count' => $r[2], 'needed' => $r[2] > 0, 'severity' => $r[2] > 0 ? $r[3] : 'none',
            'kind' => $r[4], 'list' => '/sales/team/' . $r[4], 'action' => $r[5],
        ], $rows);
        usort($out, fn ($a, $b) => [$b['needed'], $b['count']] <=> [$a['needed'], $a['count']]);   // things to do first, biggest first

        return $out;
    }
}
