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

namespace Glpi\Console\Oidc;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

use Glpi\Console\AbstractCommand;
use OidcProvider;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class OidcUnlinkCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('itsmng:oidc:unlink');
        $this->setAliases(['oidc:unlink']);
        $this->setDescription(__('Remove the identity link for an account and OpenID Connect source'));
        $this->addArgument('provider', InputArgument::REQUIRED, __('OIDC source ID'));
        $this->addArgument('user', InputArgument::REQUIRED, __('User ID'));
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        global $DB;

        $provider = filter_var($input->getArgument('provider'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $user = filter_var($input->getArgument('user'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($provider === false || $user === false) {
            throw new \InvalidArgumentException(__('Provide a valid OIDC source ID and user ID.'));
        }
        OidcProvider::load($provider, false);
        if (!$DB->delete('glpi_oidcidentities', [
            'oidcproviders_id' => $provider,
            'users_id' => $user,
            'NOT' => ['identity_key' => null],
        ])) {
            throw new \RuntimeException(__('Unable to remove the OpenID Connect identity link.'));
        }
        $output->writeln($DB->affectedRows()
            ? __('OpenID Connect identity link removed.')
            : __('No OpenID Connect identity link was found for this account and source.'));
        return 0;
    }
}
