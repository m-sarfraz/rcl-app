<?php

namespace App\Support;

/**
 * The permission catalogue — the single source of truth.
 *
 * Permissions are defined in code (the app checks them by name), grouped the
 * way the admin matrix shows them, each with a one-line description. The
 * `access:sync` seeder writes this list into the `permissions` table; super
 * admins only tick which roles hold which permission.
 *
 * Users, roles and the web admin are deliberately absent: they belong to the
 * super admin alone and cannot be delegated.
 */
final class Permissions
{
    public const GROUPS = [
        'matches' => [
            'label' => 'Schedule & Matches',
            'permissions' => [
                'matches.create' => ['Add fixtures', 'Add a fixture to the schedule.'],
                'matches.edit'   => ['Edit fixtures', 'Change date, venue, teams, overs and status of a fixture.'],
                'matches.delete' => ['Delete fixtures', 'Remove a fixture from the schedule.'],
                'matches.result' => ['Set results', 'Set or override a match result manually.'],
            ],
        ],
        'scoring' => [
            'label' => 'Scoring',
            'permissions' => [
                'scoring.score'    => ['Score matches', 'Open the scoring console: toss, line-up, ball by ball, undo.'],
                'scoring.edit'     => ['Correct scoring', 'Edit, insert or delete any delivery; change innings details; end, reopen or rebuild innings; scorebook mode.'],
                'scoring.players'  => ['Players in console', 'Add or edit players and squads from inside the scoring console.'],
                'scoring.finalize' => ['Finalize matches', 'Finalize a match — updates stats, leaders and the points table.'],
                'scoring.abandon'  => ['Abandon matches', 'Mark a match abandoned.'],
            ],
        ],
        'broadcast' => [
            'label' => 'Broadcast',
            'permissions' => [
                'broadcast.control' => ['Director panel', 'Put stream graphics on air and switch auto mode.'],
            ],
        ],
        'editions' => [
            'label' => 'Editions',
            'permissions' => [
                'editions.create' => ['Add editions', 'Start a new edition of the league.'],
                'editions.edit'   => ['Edit editions', 'Change an edition’s details and participating clubs.'],
                'editions.delete' => ['Delete editions', 'Remove an edition.'],
                'editions.summarise' => ['Summarise tournament', 'Fill and submit the end-of-edition summary: bans, warnings, demerits, fines, finance and awards.'],
            ],
        ],
        'teams' => [
            'label' => 'Teams',
            'permissions' => [
                'teams.create'   => ['Add clubs', 'Register a new club.'],
                'teams.edit'     => ['Edit clubs', 'Change name, logo, cover photo and squad. Team-scoped roles edit only their own club.'],
                'teams.delete'   => ['Delete clubs', 'Remove a club.'],
                'teams.captains' => ['Assign captains', 'Assign captain and vice-captain.'],
                'teams.status'   => ['Freeze / ban clubs', 'Mark a club banned or not participating for an edition. Its captain’s access becomes read-only at once.'],
            ],
        ],
        'players' => [
            'label' => 'Players',
            'permissions' => [
                'players.create' => ['Add players', 'Register a new player.'],
                'players.edit'   => ['Edit players', 'Change a player’s details and photo.'],
                'players.delete' => ['Delete players', 'Remove a player.'],
            ],
        ],
        'discipline' => [
            'label' => 'Discipline',
            'permissions' => [
                'fines.manage'       => ['Manage fines', 'Issue, edit and delete fines.'],
                'fines.status'       => ['Fine payments', 'Mark fines paid or waived.'],
                'demerits.manage'    => ['Demerit points', 'Issue and remove demerit points.'],
                'bans.manage'        => ['Bowling bans', 'Ban or clear a bowling action.'],
                'suspensions.manage' => ['Suspensions', 'Suspend or reinstate players.'],
            ],
        ],
        'finance' => [
            'label' => 'Finance',
            'permissions' => [
                'finance.view'   => ['View ledger', 'See the finance ledger.'],
                'finance.manage' => ['Manage ledger', 'Add, edit and delete any transaction.'],
                'finance.expense' => ['Record expenses', 'Add expenses and income at any time (with receipt photo). Cannot delete.'],
            ],
        ],
        'cabinet' => [
            'label' => 'Cabinet & Sponsors',
            'permissions' => [
                'vcc.manage'      => ['Cabinet', 'Edit VCC cabinet members.'],
                'meetings.manage' => ['Meetings', 'Add and edit VCC meetings and their agendas.'],
                'sponsors.manage' => ['Sponsors', 'Add, edit and remove sponsors.'],
            ],
        ],
        'engagement' => [
            'label' => 'Engagement',
            'permissions' => [
                'polls.manage'         => ['Polls', 'Create, open, close and delete fan polls.'],
                'notifications.manage' => ['Ticker notices', 'Post and remove ticker notices.'],
                'banners.manage'       => ['Banners', 'Manage home-screen banners.'],
            ],
        ],
        'settings' => [
            'label' => 'Settings',
            'permissions' => [
                'settings.manage' => ['League settings', 'Meeting info and league-wide settings.'],
            ],
        ],
    ];

    /** Every permission name, flat. */
    public static function all(): array
    {
        $names = [];
        foreach (self::GROUPS as $group) {
            foreach ($group['permissions'] as $name => $_) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public static function exists(string $name): bool
    {
        return in_array($name, self::all(), true);
    }

    /** Permissions that a team-scoped role (e.g. Captain) may only use on its own club. */
    public const TEAM_SCOPED = ['teams.edit', 'teams.captains', 'players.create', 'players.edit'];

    /**
     * Default role → permission sets, applied once when upgrading to v1.0.1
     * (and to roles created fresh). After that, the super admin owns them.
     */
    public static function defaults(): array
    {
        $scoring = ['scoring.score', 'scoring.edit', 'scoring.players', 'scoring.finalize', 'scoring.abandon', 'broadcast.control'];
        // A captain looks after their own club: details, squad and players (all club-scoped).
        $captain = ['teams.edit', 'players.create', 'players.edit'];

        return [
            'senior_cabinet' => array_values(array_unique(array_merge($captain, $scoring, [
                'teams.create', 'teams.captains', 'players.create', 'players.edit',
                'matches.create', 'matches.edit', 'matches.result',
            ]))),
            'scorer' => array_merge($scoring, ['teams.edit', 'players.create', 'players.edit']),
            'captain' => $captain,
            'treasurer' => ['finance.view', 'finance.manage', 'finance.expense', 'fines.status'],
            'disciplinary_committee' => ['fines.manage', 'fines.status', 'demerits.manage', 'bans.manage', 'suspensions.manage'],
            'team_manager' => ['teams.edit', 'players.create', 'players.edit'],
            'umpire' => [],
            'fan' => [],
        ];
    }

    /**
     * Permissions added after v1.0.1 are granted to existing roles once, per
     * catalogue version, without touching anything the super admin ticked.
     *
     * @return array<string, array<string, string[]>> version → role → permissions
     */
    public const GRANTS = [
        '4' => [
            'senior_cabinet' => ['meetings.manage', 'teams.status'],
            'treasurer'      => ['finance.expense'],
        ],
    ];

    /** Roles that exist out of the box. `locked` roles cannot have permissions edited. */
    public const ROLES = [
        'super_admin'            => ['Super Admin', 'Full access to everything, in the app and the web admin.', true, false],
        'senior_cabinet'         => ['Senior Cabinet', 'Schedule, scoring, clubs, players and captains.', false, false],
        'scorer'                 => ['Scorer', 'Scores matches and manages everything inside the scoring console.', false, false],
        'captain'                => ['Captain', 'Edits their own club.', false, true],
        'treasurer'              => ['Treasurer', 'Finance ledger and fine payments.', false, false],
        'disciplinary_committee' => ['Disciplinary Committee', 'Fines, demerits, bans and suspensions.', false, false],
        'team_manager'           => ['Team Manager', 'Club squads and players.', false, false],
        'umpire'                 => ['Umpire', 'Match official. View only for now.', false, false],
        'fan'                    => ['Fan', 'Default for new sign-ups. Public app only.', true, false],
    ];
}
