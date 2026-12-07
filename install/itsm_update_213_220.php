<?php

/**
 * ---------------------------------------------------------------------
 * ITSM-NG
 * Copyright (C) 2026 ITSM-NG and contributors.
 *
 * https://www.itsm-ng.org
 *
 * based on GLPI - Gestionnaire Libre de Parc Informatique
 * Copyright (C) 2003-2014 by the INDEPNET Development Team.
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of ITSM-NG.
 *
 * ITSM-NG is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * ITSM-NG is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with ITSM-NG. If not, see <http://www.gnu.org/licenses/>.
 * ---------------------------------------------------------------------
 */

/**
 * Update ITSM-NG from 2.1.3 to 2.2.0
 *
 * @return bool for success (will die for most error)
 **/
function update213to220(): bool
{
    /** @global Migration $migration */
    global $DB, $migration;

    $migration->displayTitle(sprintf(__('Update to %s'), '2.2.0'));
    $migration->setVersion('2.2.0');

    $migration->addField('glpi_requesttypes', 'ticket_highlight_color', "varchar(7) NOT NULL DEFAULT '#fff2cc'");
    $migration->addField('glpi_requesttypes', 'highlight_ticket_rows', 'bool');
    $migration->addField('glpi_requesttypes', 'highlight_ticket_page', 'bool');

    $migration->addConfig([
        'child_ticket_propagate_processing' => 0,
        'child_ticket_propagate_solved' => 0,
        'child_ticket_propagate_closed' => 0,
        'child_ticket_propagate_public_followups' => 0,
    ]);

    if (!$DB->fieldExists('glpi_entities', 'lock_ticket_date')) {
        $migration->addField(
            'glpi_entities',
            'lock_ticket_date',
            "tinyint(1) NOT NULL DEFAULT '-2'",
            [
               'after'     => 'anonymize_support_agents',
               'value'     => -2,  // Inherit as default value
               'update'    => 0,   // Not enabled for root entity
               'condition' => 'WHERE `id` = 0',
            ]
        );
    }

    if (!$DB->fieldExists('glpi_entities', 'requesters_private_ticket_content')) {
        $migration->addField(
            'glpi_entities',
            'requesters_private_ticket_content',
            'integer',
            [
               'after'     => 'lock_ticket_date',
               'value'     => -2,  // Inherit as default value
               'update'    => 0,   // Not enabled for root entity
               'condition' => 'WHERE `id` = 0',
            ]
        );
    }

    $migration->displayMessage("Add group restrictions for task and solution templates");

    $DB->queryOrDie(
        "CREATE TABLE IF NOT EXISTS `glpi_groups_tasktemplates` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `tasktemplates_id` int(11) NOT NULL DEFAULT '0',
            `groups_id` int(11) NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`tasktemplates_id`,`groups_id`),
            KEY `groups_id` (`groups_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
        $DB->error()
    );

    $DB->queryOrDie(
        "CREATE TABLE IF NOT EXISTS `glpi_groups_solutiontemplates` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `solutiontemplates_id` int(11) NOT NULL DEFAULT '0',
            `groups_id` int(11) NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`solutiontemplates_id`,`groups_id`),
            KEY `groups_id` (`groups_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
        $DB->error()
    );

    $task_tables = [
        'glpi_tickettasks'  => 'tickets_id',
        'glpi_problemtasks' => 'problems_id',
        'glpi_changetasks'  => 'changes_id',
    ];

    foreach ($task_tables as $table => $after) {
        $migration->addField($table, 'title', 'string', ['after' => $after]);
    }
    $migration->addField('glpi_tasktemplates', 'title', 'string', ['after' => 'name']);

    $migration->addField('glpi_queuednotifications', 'generated_attachments', 'text');

    if (!$DB->tableExists('glpi_appointmenttargets')) {
        $query = "CREATE TABLE `glpi_appointmenttargets` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `itemtype` varchar(100) COLLATE utf8_unicode_ci NOT NULL,
          `items_id` int(11) NOT NULL DEFAULT '0',
          `entities_id` int(11) NOT NULL DEFAULT '0',
          `is_recursive` tinyint(1) NOT NULL DEFAULT '0',
          `comment` text COLLATE utf8_unicode_ci,
          `is_active` tinyint(1) NOT NULL DEFAULT '1',
          `is_deleted` tinyint(1) NOT NULL DEFAULT '0',
          PRIMARY KEY (`id`),
          UNIQUE KEY `item` (`itemtype`,`items_id`),
          KEY `entities_id` (`entities_id`),
          KEY `is_recursive` (`is_recursive`),
          KEY `is_active` (`is_active`),
          KEY `is_deleted` (`is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
        $DB->queryOrDie($query, '2.2.0 add appointment targets');
    }
    $DB->queryOrDie(
        "UPDATE `glpi_appointmenttargets`
         SET `entities_id` = 0
         WHERE `entities_id` < 0",
        '2.2.0 normalize appointment target entities'
    );

    if (!$DB->tableExists('glpi_appointmentavailabilities')) {
        $query = "CREATE TABLE `glpi_appointmentavailabilities` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `appointmenttargets_id` int(11) NOT NULL DEFAULT '0',
          `day` tinyint(1) NOT NULL DEFAULT '1',
          `begin` time DEFAULT NULL,
          `end` time DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `appointmenttargets_id` (`appointmenttargets_id`),
          KEY `day` (`day`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
        $DB->queryOrDie($query, '2.2.0 add appointment availabilities');
    }

    if (!$DB->tableExists('glpi_appointmentunavailabilities')) {
        $query = "CREATE TABLE `glpi_appointmentunavailabilities` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `appointmenttargets_id` int(11) NOT NULL DEFAULT '0',
          `begin` datetime DEFAULT NULL,
          `end` datetime DEFAULT NULL,
          `is_available` tinyint(1) NOT NULL DEFAULT '0',
          `comment` text COLLATE utf8_unicode_ci,
          PRIMARY KEY (`id`),
          KEY `appointmenttargets_id` (`appointmenttargets_id`),
          KEY `begin` (`begin`),
          KEY `end` (`end`),
          KEY `is_available` (`is_available`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
        $DB->queryOrDie($query, '2.2.0 add appointment unavailabilities');
    }

    if (!$DB->tableExists('glpi_appointments')) {
        $query = "CREATE TABLE `glpi_appointments` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `uuid` varchar(255) COLLATE utf8_unicode_ci DEFAULT NULL,
          `appointmenttargets_id` int(11) NOT NULL DEFAULT '0',
          `users_id` int(11) NOT NULL DEFAULT '0',
          `entities_id` int(11) NOT NULL DEFAULT '0',
          `is_recursive` tinyint(1) NOT NULL DEFAULT '0',
          `date` timestamp NULL DEFAULT NULL,
          `users_id_requester` int(11) NOT NULL DEFAULT '0',
          `name` varchar(255) COLLATE utf8_unicode_ci DEFAULT NULL,
          `text` text COLLATE utf8_unicode_ci,
          `begin` datetime DEFAULT NULL,
          `end` datetime DEFAULT NULL,
          `state` int(11) NOT NULL DEFAULT '0',
          `is_deleted` tinyint(1) NOT NULL DEFAULT '0',
          `date_mod` timestamp NULL DEFAULT NULL,
          `date_creation` timestamp NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uuid` (`uuid`),
          KEY `appointmenttargets_id` (`appointmenttargets_id`),
          KEY `users_id` (`users_id`),
          KEY `entities_id` (`entities_id`),
          KEY `is_recursive` (`is_recursive`),
          KEY `users_id_requester` (`users_id_requester`),
          KEY `begin` (`begin`),
          KEY `end` (`end`),
          KEY `is_deleted` (`is_deleted`),
          KEY `date_mod` (`date_mod`),
          KEY `date_creation` (`date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
        $DB->queryOrDie($query, '2.2.0 add appointments');
    }

    if (countElementsInTable('glpi_notificationtemplates', ['itemtype' => 'Appointment']) == 0) {
        $DB->insert(
            'glpi_notificationtemplates',
            [
              'name'     => 'Appointments',
              'itemtype' => 'Appointment',
            ]
        );
        $template_id = $DB->insertId();
        $DB->insert(
            'glpi_notificationtemplatetranslations',
            [
              'notificationtemplates_id' => $template_id,
              'language'                 => '',
              'subject'                  => '##appointment.action##',
              'content_text'             => "##lang.appointment.title##: ##appointment.title##\n"
                 . "##lang.appointment.requester##: ##appointment.requester##\n"
                 . "##lang.appointment.target##: ##appointment.target##\n"
                 . "##lang.appointment.begin##: ##appointment.begin##\n"
                 . "##lang.appointment.end##: ##appointment.end##\n"
                 . "##lang.appointment.comment##: ##appointment.comment##\n"
                 . "##appointment.url##",
              'content_html'             => '&lt;p&gt;&lt;strong&gt;##appointment.title##&lt;/strong&gt;&lt;/p&gt;'
                 . '&lt;p&gt;##lang.appointment.requester##: ##appointment.requester##&lt;br /&gt;'
                 . '##lang.appointment.target##: ##appointment.target##&lt;br /&gt;'
                 . '##lang.appointment.begin##: ##appointment.begin##&lt;br /&gt;'
                 . '##lang.appointment.end##: ##appointment.end##&lt;br /&gt;'
                 . '##lang.appointment.comment##: ##appointment.comment##&lt;/p&gt;'
                 . '&lt;p&gt;&lt;a href="##appointment.url##"&gt;##appointment.url##&lt;/a&gt;&lt;/p&gt;',
            ]
        );
    } else {
        $template = new NotificationTemplate();
        $template->getFromDBByCrit(['itemtype' => 'Appointment']);
        $template_id = $template->fields['id'];
    }

    foreach (['new' => 'New Appointment', 'update' => 'Update Appointment', 'delete' => 'Delete Appointment'] as $event => $name) {
        if (countElementsInTable('glpi_notifications', ['itemtype' => 'Appointment', 'event' => $event]) > 0) {
            continue;
        }
        $DB->insert(
            'glpi_notifications',
            [
              'name'         => $name,
              'itemtype'     => 'Appointment',
              'event'        => $event,
              'is_recursive' => 1,
              'is_active'    => 1,
            ]
        );
        $notification_id = $DB->insertId();
        $DB->insert(
            'glpi_notifications_notificationtemplates',
            [
              'notifications_id'         => $notification_id,
              'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
              'notificationtemplates_id' => $template_id,
            ]
        );
        foreach ([Notification::AUTHOR, NotificationTargetAppointment::APPOINTMENT_RECEIVER] as $target) {
            $DB->insert(
                'glpi_notificationtargets',
                [
                  'items_id'         => $target,
                  'type'             => Notification::USER_TYPE,
                  'notifications_id' => $notification_id,
                ]
            );
        }
    }

    $migration->addRight('appointment', CREATE, [
       'planning' => Planning::READMY
    ]);

    $DB->updateOrDie(
        'glpi_profilerights AS appointment_right',
        [
          'appointment_right.rights' => new QueryExpression(
              $DB->quoteName('appointment_right.rights') . ' | ' . UPDATE
          ),
        ],
        [
          'appointment_right.name' => 'appointment',
          'config_right.name'     => 'config',
          new QueryExpression(
              '(' . $DB->quoteName('config_right.rights') . ' & ' . (READ | UPDATE) . ') = ' . (READ | UPDATE)
          ),
        ],
        '2.2.0 add appointment management rights',
        [
          'INNER JOIN' => [
             'glpi_profilerights AS config_right' => [
                'FKEY' => [
                   'appointment_right' => 'profiles_id',
                   'config_right'     => 'profiles_id',
                ],
             ],
          ],
        ]
    );

    $migration->executeMigration();
    migrateOidcTo220();

    return true;
}

/** Upgrade the OIDC schema and convert legacy sources. */
function migrateOidcTo220(): void
{
    global $DB;
    $DB->disableTableCaching();
    $DB->queryOrDie(
        <<<'SQL'
CREATE TABLE IF NOT EXISTS `glpi_oidcproviders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `button_label` varchar(255) NOT NULL DEFAULT '',
  `button_color` varchar(7) NOT NULL DEFAULT '',
  `button_icon` varchar(64) NOT NULL DEFAULT '',
  `issuer` varchar(1024) COLLATE utf8_bin NOT NULL,
  `client_id` varchar(255) NOT NULL,
  `client_secret` text,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `scope` text,
  `proxy` varchar(255) DEFAULT NULL,
  `cert` varchar(255) DEFAULT NULL,
  `logout_redirect` varchar(1024) DEFAULT NULL,
  `link_method` varchar(32) NOT NULL DEFAULT 'none',
  `login_claim` varchar(255) NOT NULL DEFAULT '/preferred_username',
  `login_claim_source` varchar(16) NOT NULL DEFAULT 'userinfo',
  `email_claim` varchar(255) NOT NULL DEFAULT '/email',
  `email_claim_source` varchar(16) NOT NULL DEFAULT 'userinfo',
  `allow_missing_email_verified` tinyint(1) NOT NULL DEFAULT 0,
  `allow_provisioning` tinyint(1) NOT NULL DEFAULT 0,
  `use_pkce` tinyint(1) NOT NULL DEFAULT 1,
  `required_plugin` varchar(100) NOT NULL DEFAULT '',
  `is_legacy` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_link_users` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_login_fallback` varchar(16) NOT NULL DEFAULT 'sub',
  `date_mod` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
SQL, 'Unable to create the OIDC schema'
    );
    $DB->queryOrDie(
        <<<'SQL'
CREATE TABLE IF NOT EXISTS `glpi_oidcmappings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `oidcproviders_id` int(11) NOT NULL,
  `claim_source` varchar(16) NOT NULL DEFAULT 'userinfo',
  `claim_path` varchar(255) NOT NULL,
  `target` varchar(100) NOT NULL,
  `sync_mode` varchar(16) NOT NULL DEFAULT 'always',
  `missing_policy` varchar(16) NOT NULL DEFAULT 'preserve',
  `clear_empty_groups` tinyint(1) NOT NULL DEFAULT 0,
  `transform` varchar(16) NOT NULL DEFAULT 'none',
  `lookup_mode` varchar(16) NOT NULL DEFAULT 'id',
  PRIMARY KEY (`id`),
  UNIQUE KEY `provider_target` (`oidcproviders_id`,`target`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
SQL, 'Unable to create the OIDC schema'
    );
    $DB->queryOrDie(
        <<<'SQL'
CREATE TABLE IF NOT EXISTS `glpi_oidcidentities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `oidcproviders_id` int(11) NOT NULL,
  `users_id` int(11) NOT NULL,
  `issuer` varchar(1024) COLLATE utf8_bin DEFAULT NULL,
  `subject` varchar(255) COLLATE utf8_bin DEFAULT NULL,
  `identity_key` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `last_login` timestamp NULL DEFAULT NULL,
  `needs_sync` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `provider_identity` (`oidcproviders_id`,`identity_key`),
  UNIQUE KEY `provider_user` (`oidcproviders_id`,`users_id`),
  KEY `users_id` (`users_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
SQL, 'Unable to create the OIDC schema'
    );
    $DB->queryOrDie(
        <<<'SQL'
CREATE TABLE IF NOT EXISTS `glpi_oidcgroupusers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `oidcproviders_id` int(11) NOT NULL,
  `groups_users_id` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `provider_membership` (`oidcproviders_id`,`groups_users_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
SQL, 'Unable to create the OIDC schema'
    );
    foreach (['button_label' => 255, 'button_color' => 7, 'button_icon' => 64] as $field => $length) {
        if (!$DB->fieldExists('glpi_oidcproviders', $field, false)) {
            $DB->queryOrDie("ALTER TABLE glpi_oidcproviders ADD `$field` varchar($length) NOT NULL DEFAULT ''", 'Unable to add OIDC button settings');
        }
    }
    $iconField = $DB->getField('glpi_oidcproviders', 'button_icon', false);
    if (($iconField['Type'] ?? '') === 'varchar(32)') {
        $DB->queryOrDie(
            "ALTER TABLE glpi_oidcproviders MODIFY `button_icon` varchar(64) NOT NULL DEFAULT ''",
            'Unable to widen the OIDC button icon field'
        );
    }
    if (!$DB->fieldExists('glpi_oidcproviders', 'allow_missing_email_verified', false)) {
        $DB->queryOrDie(
            'ALTER TABLE glpi_oidcproviders ADD `allow_missing_email_verified` tinyint(1) NOT NULL DEFAULT 0 AFTER `email_claim_source`',
            'Unable to add the OIDC email verification setting'
        );
    }
    if (!$DB->fieldExists('glpi_oidcmappings', 'clear_empty_groups', false)) {
        $DB->queryOrDie(
            'ALTER TABLE glpi_oidcmappings ADD `clear_empty_groups` tinyint(1) NOT NULL DEFAULT 0 AFTER `missing_policy`',
            'Unable to add the OIDC empty group policy'
        );
    }
    if (!$DB->request("SHOW INDEX FROM glpi_oidcidentities WHERE Key_name = 'provider_user'")->next()) {
        $DB->queryOrDie(
            'ALTER TABLE glpi_oidcidentities ADD UNIQUE KEY `provider_user` (`oidcproviders_id`, `users_id`)',
            'Unable to add the OIDC identity constraint. Check for accounts with multiple links to the same source.'
        );
    }
    if ($DB->tableExists('glpi_oidc_config')) {
        $legacy = $DB->request('glpi_oidc_config');
        $mappings = $DB->tableExists('glpi_oidc_mapping') ? $DB->request('glpi_oidc_mapping') : [];
        if (count($legacy) > 1 || count($mappings) > 1) {
            throw new RuntimeException('Multiple legacy OIDC configurations require explicit reconciliation before migration.');
        }
        // A committed legacy source also covers a retry after cleanup was interrupted.
        $copied = $DB->request(['FROM' => 'glpi_oidcproviders', 'WHERE' => ['is_legacy' => 1]])->next();
        $source = $legacy->next();
        if ($source && !$copied) {
            $DB->beginTransaction();
            try {
                migrateLegacyOidcSource($source, $mappings ? ($mappings->next() ?: []) : []);
                $DB->commit();
            } catch (Throwable $e) {
                $DB->rollback();
                throw $e;
            }
        }
    }
    // Commit copied settings before dropping legacy tables so interrupted cleanup can be retried.
    foreach (['glpi_oidc_config', 'glpi_oidc_users'] as $table) {
        if ($DB->tableExists($table)) {
            $DB->queryOrDie('DROP TABLE `' . $table . '`', 'Unable to remove legacy OIDC table');
        }
    }
    $kind = $DB->request("SHOW FULL TABLES LIKE 'glpi_oidc_mapping'")->next();
    if ($kind && in_array('BASE TABLE', $kind, true)) {
        $DB->queryOrDie('DROP TABLE `glpi_oidc_mapping`', 'Unable to remove legacy OIDC mappings');
    }
    createOidcLegacyMappingView();
    Config::deleteConfigurationValues('core', ['oidc_schema_ready', 'oidc_migration_completed']);
}

/** Copy singleton settings within the migration transaction. */
function migrateLegacyOidcSource(array $legacy, array $mapping)
{
    global $DB;
    $secret = $legacy['ClientSecret'] ?? '';
    $pointer = function ($key) {
        return '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
    };
    $state = Config::getConfigurationValues('core', ['itsmversion']);
    $fallback = version_compare($state['itsmversion'] ?? '1.0.0', '2.0.0', '>=') ? 'name' : 'sub';
    $loginClaim = empty($mapping['name']) ? '/' . $fallback : $pointer($mapping['name']);
    $DB->insertOrDie('glpi_oidcproviders', array_map(function ($value) {
        return is_string($value) ? Oidc::literal($value) : $value;
    }, [
        'name' => 'OpenID Connect', 'issuer' => $legacy['Provider'] ?? '',
        'client_id' => $legacy['ClientID'] ?? '', 'client_secret' => $secret,
        'is_active' => $legacy['is_activate'] ?? 0, 'scope' => $legacy['scope'] ?? '',
        'proxy' => $legacy['proxy'] ?? '', 'cert' => $legacy['cert'] ?? '',
        'logout_redirect' => $legacy['logout'] ?? '', 'link_method' => 'legacy',
        'login_claim' => $loginClaim, 'email_claim' => !empty($mapping['email']) ? $pointer($mapping['email']) : '/email',
        'allow_provisioning' => 1, 'use_pkce' => 0, 'is_legacy' => 1, 'legacy_link_users' => $legacy['sso_link_users'] ?? 1,
        'legacy_login_fallback' => $fallback,
        'date_mod' => $_SESSION['glpi_currenttime'],
    ]));
    $id = (int) $DB->insertId();
    foreach (['name' => 'name', 'given_name' => 'firstname', 'family_name' => 'realname',
        'picture' => 'picture', 'email' => 'email', 'locale' => 'language', 'phone_number' => 'phone', 'group' => 'groups'] as $claim => $target) {
        if (empty($mapping[$claim])) {
            continue;
        }
        // Legacy keys are literal, including keys containing a slash or tilde.
        $path = '/' . str_replace(['~', '/'], ['~0', '~1'], $mapping[$claim]);
        $DB->insertOrDie('glpi_oidcmappings', array_map(function ($value) {
            return is_string($value) ? Oidc::literal($value) : $value;
        }, ['oidcproviders_id' => $id, 'claim_path' => $path,
            'target' => $target, 'lookup_mode' => $target === 'groups' ? 'create' : 'id']));
    }
    migrateLegacyOidcUsers($id);
    Config::setConfigurationValues('core', ['oidc_auto_login_provider' => !empty($legacy['is_forced']) && !empty($legacy['is_activate']) ? $id : 0]);
}

/** Leave issuer and subject unset until the user completes a verified OIDC login. */
function migrateLegacyOidcUsers($providerId)
{
    global $DB;
    if (!$DB->tableExists('glpi_oidc_users')) {
        return;
    }
    $users = [];
    foreach ($DB->request('glpi_oidc_users') as $row) {
        $userId = (int) $row['user_id'];
        if ($userId < 1 || isset($users[$userId])) {
            continue;
        }
        $existing = $DB->request(['FROM' => 'glpi_users', 'WHERE' => ['id' => $userId]]);
        if (!count($existing)) {
            continue;
        }
        $DB->insertOrDie('glpi_oidcidentities', ['oidcproviders_id' => $providerId, 'users_id' => $userId,
            'needs_sync' => empty($row['update']) ? 1 : 0]);
        $users[$userId] = true;
    }
}

/** Expose migrated claim names to importers that still read glpi_oidc_mapping. */
function createOidcLegacyMappingView()
{
    global $DB;
    $columns = [];
    foreach (['name' => 'name', 'given_name' => 'firstname', 'family_name' => 'realname', 'picture' => 'picture',
        'email' => 'email', 'locale' => 'language', 'phone_number' => 'phone', 'group' => 'groups'] as $old => $target) {
        $columns[] = "COALESCE(MAX(CASE WHEN m.target = '$target' THEN REPLACE(REPLACE(SUBSTRING(m.claim_path, 2), '~1', '/'), '~0', '~') END), '') AS `$old`";
    }
    $DB->queryOrDie(
        "CREATE OR REPLACE SQL SECURITY INVOKER VIEW `glpi_oidc_mapping` AS SELECT 0 AS id, " . implode(', ', $columns)
        . ", p.date_mod FROM glpi_oidcproviders p LEFT JOIN glpi_oidcmappings m ON m.oidcproviders_id = p.id WHERE p.is_legacy = 1 GROUP BY p.id, p.date_mod",
        'Unable to create the legacy OIDC mapping view'
    );
}
