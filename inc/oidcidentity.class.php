<?php

/**
 * ---------------------------------------------------------------------
 * ITSM-NG
 * Copyright (C) 2022 ITSM-NG and contributors.
 *
 * https://www.itsm-ng.org/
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

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Associate provider-issued (issuer, subject) pairs with local users. */
class OidcIdentity extends CommonDBTM
{
    public static $rightname = 'config';

    public static function key($issuer, $subject)
    {
        return hash('sha256', strlen($issuer) . ':' . $issuer . $subject);
    }

    public static function findUser(array $provider, array $identity)
    {
        global $DB;
        $row = $DB->request(['FROM' => 'glpi_oidcidentities', 'WHERE' => [
            'oidcproviders_id' => $provider['id'], 'identity_key' => self::key($identity['iss'], $identity['sub']),
        ]])->next();
        if ($row && ($row['issuer'] !== $identity['iss'] || $row['subject'] !== $identity['sub'])) {
            throw new RuntimeException('Conflicting OIDC identity.');
        }
        return $row ? (int) $row['users_id'] : null;
    }

    public static function bind(array $provider, array $identity, $userId)
    {
        global $DB;
        $existing = self::findUser($provider, $identity);
        if ($existing !== null && $existing !== (int) $userId) {
            throw new RuntimeException('This OIDC identity is already associated with another account.');
        }
        $userId = (int) $userId;
        if ($existing !== null) {
            return;
        }
        $providerId = (int) $provider['id'];
        $key = self::key($identity['iss'], $identity['sub']);
        $pending = $DB->request(['FROM' => 'glpi_oidcidentities', 'WHERE' => [
            'oidcproviders_id' => $providerId, 'users_id' => $userId,
        ]])->next();
        if ($pending && $pending['identity_key'] !== null) {
            throw new RuntimeException('This account already has an identity for this OIDC source.');
        }

        // Promote the migrated placeholder in place. The unique keys guard both directions of a concurrent link.
        $statement = $DB->prepare($pending
            ? 'UPDATE glpi_oidcidentities SET issuer = ?, subject = ?, identity_key = ? WHERE oidcproviders_id = ? AND users_id = ? AND identity_key IS NULL'
            : 'INSERT INTO glpi_oidcidentities (issuer, subject, identity_key, oidcproviders_id, users_id) VALUES (?, ?, ?, ?, ?)');
        if (!$statement) {
            throw new RuntimeException('Unable to prepare the OIDC identity association.');
        }
        try {
            $statement->bind_param('sssii', $identity['iss'], $identity['sub'], $key, $providerId, $userId);
            if (!$statement->execute() || $statement->affected_rows !== 1) {
                throw new RuntimeException('Unable to associate OIDC identity.');
            }
        } finally {
            $statement->close();
        }
    }

    public static function resolve(array $provider, array $identity, array $claims)
    {
        $id = self::findUser($provider, $identity);
        if ($id !== null) {
            return $id;
        }
        $matched = self::resolveWithPlugins($provider, $identity, $claims);
        if ($matched !== null) {
            return $matched;
        }
        switch ($provider['link_method']) {
            case 'plugin':
                throw new RuntimeException('The OIDC source plugin did not resolve an account.');
            case 'none':
                return null;
            case 'email':
                $ids = self::matchEmail($provider, $claims);
                break;
            default:
                $ids = self::matchUsername($provider, $claims);
        }
        if (count($ids) > 1) {
            throw new RuntimeException('OIDC account matching is ambiguous.');
        }
        return $ids[0] ?? null;
    }

    private static function resolveWithPlugins(array $provider, array $identity, array $claims)
    {
        global $PLUGIN_HOOKS;
        $context = [
            'provider' => $provider, 'identity' => $identity, 'claims' => $claims,
            'decision' => 'continue', 'users_id' => null,
        ];
        $matched = null;
        foreach ($PLUGIN_HOOKS['oidc_resolve_user'] ?? [] as $plugin => $callback) {
            if (!Plugin::isPluginActive($plugin)) {
                continue;
            }
            $response = Plugin::doOneHook($plugin, $callback, $context);
            if (!is_array($response) || !in_array($response['decision'] ?? '', ['continue', 'match', 'deny'], true)) {
                throw new RuntimeException('Invalid OIDC account-resolution response.');
            }
            if ($response['decision'] === 'deny') {
                throw new RuntimeException('OIDC login was denied by the source plugin.');
            }
            if ($response['decision'] !== 'match') {
                continue;
            }
            if (filter_var($response['users_id'], FILTER_VALIDATE_INT) === false || (int) $response['users_id'] < 1) {
                throw new RuntimeException('Invalid OIDC user association.');
            }
            if ($matched !== null && $matched !== (int) $response['users_id']) {
                throw new RuntimeException('Conflicting OIDC plugin account matches.');
            }
            $matched = (int) $response['users_id'];
        }
        return $matched;
    }

    private static function matchEmail(array $provider, array $claims)
    {
        global $DB;
        $payload = $claims[$provider['email_claim_source'] ?? 'userinfo'];
        $email = OidcMapping::claim($payload, $provider['email_claim']);
        if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Initial email linking requires a verified email claim.');
        }
        $allowMissingVerification = (int) ($provider['allow_missing_email_verified'] ?? 0) === 1;
        if (
            array_key_exists('email_verified', $payload)
                ? $payload['email_verified'] !== true || ($payload['email'] ?? null) !== $email
                : !$allowMissingVerification
        ) {
            throw new RuntimeException('Initial email linking requires a verified email claim.');
        }

        $candidates = $DB->request([
            'FROM' => 'glpi_users',
            'WHERE' => [
                'authtype' => [Auth::LDAP, Auth::EXTERNAL],
                'id' => new QuerySubQuery([
                    'SELECT' => 'users_id',
                    'FROM' => 'glpi_useremails',
                    'WHERE' => ['email' => Oidc::literal($email)],
                ]),
            ],
        ]);
        $ids = [];
        foreach ($candidates as $user) {
            if (self::canAutomaticallyLink($user)
                && ((int) $user['authtype'] === Auth::EXTERNAL || self::hasDirectoryEmail($user, $email))) {
                $ids[] = (int) $user['id'];
            }
        }
        return $ids;
    }

    private static function hasDirectoryEmail(array $user, $email)
    {
        $directory = new AuthLDAP();
        if (empty($user['user_dn']) || !$directory->getFromDB($user['auths_id']) || empty($directory->fields['is_active'])) {
            return false;
        }
        $attributes = array_intersect_key(AuthLDAP::getSyncFields($directory->fields), array_flip(['email1', 'email2', 'email3', 'email4']));
        $attributes = array_values(array_unique(array_filter($attributes)));
        if (!$attributes || !($connection = AuthLDAP::tryToConnectToServer($directory->fields, '', ''))) {
            throw new RuntimeException('Unable to verify the OIDC email against the LDAP directory.');
        }
        try {
            $result = @ldap_read($connection, $user['user_dn'], '(objectClass=*)', $attributes);
            if ($result === false) {
                throw new RuntimeException('Unable to verify the OIDC email against the LDAP directory.');
            }
            $entries = AuthLDAP::get_entries_clean($connection, $result);
            foreach ($attributes as $attribute) {
                foreach ($entries[0][strtolower($attribute)] ?? [] as $address) {
                    if (is_string($address) && strcasecmp($address, $email) === 0) {
                        return true;
                    }
                }
            }
            return false;
        } finally {
            ldap_unbind($connection);
        }
    }

    private static function canAutomaticallyLink(array $user)
    {
        global $DB;
        if ((int) $user['authtype'] === Auth::DB_GLPI) {
            return false;
        }
        $profiles = array_column(Profile_User::getForUser($user['id']), 'profiles_id');
        if (!$profiles) {
            return true;
        }

        return !count($DB->request([
            'FROM' => 'glpi_profilerights',
            'WHERE' => [
                'profiles_id' => $profiles,
                'OR' => [
                    ['name' => 'config', 'rights' => ['&', UPDATE]],
                    ['name' => 'profile', 'rights' => ['&', CREATE | UPDATE]],
                    ['name' => 'user', 'rights' => ['&', CREATE | UPDATE | User::UPDATEAUTHENT]],
                ],
            ],
        ]));
    }

    private static function matchUsername(array $provider, array $claims)
    {
        global $DB;
        $username = Oidc::username($provider, $claims);
        $rows = $DB->request(['FROM' => 'glpi_users', 'WHERE' => ['name' => Oidc::literal($username)]]);
        $ids = [];
        foreach ($rows as $row) {
            if ($row['name'] !== $username || !self::canAutomaticallyLink($row) || !self::canLinkLegacyUser($provider, $row)) {
                continue;
            }
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    private static function canLinkLegacyUser(array $provider, array $user)
    {
        global $DB;
        if ($provider['link_method'] !== 'legacy' || !empty($provider['legacy_link_users'])) {
            return true;
        }
        if ((int) $user['authtype'] !== Auth::EXTERNAL) {
            return false;
        }
        $pending = $DB->request(['FROM' => 'glpi_oidcidentities', 'WHERE' => [
            'users_id' => $user['id'], 'oidcproviders_id' => $provider['id'], 'identity_key' => null,
        ]]);
        if (count($pending)) {
            return true;
        }
        $other = $DB->request(['FROM' => 'glpi_oidcidentities', 'WHERE' => [
            'users_id' => $user['id'], 'oidcproviders_id' => ['!=', $provider['id']],
        ]]);
        return count($other) === 0;
    }
}
