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
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class OidcCheckIssuersCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('itsmng:oidc:check_issuers');
        $this->setAliases(['oidc:check-issuers']);
        $this->setDescription(__('Check saved OpenID Connect issuers before or after a database upgrade'));
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        global $DB;

        $sources = $DB->tableExists('glpi_oidcproviders') ? OidcProvider::all(true) : [];
        if ($DB->tableExists('glpi_oidc_config')) {
            foreach ($DB->request(['FROM' => 'glpi_oidc_config', 'WHERE' => ['is_activate' => 1]]) as $legacy) {
                $sources[] = [
                    'name' => __('Legacy OpenID Connect'),
                    'issuer' => $legacy['Provider'],
                    'proxy' => $legacy['proxy'],
                    'cert' => $legacy['cert'],
                ];
            }
        }
        if (!$sources) {
            $output->writeln(__('No active OpenID Connect sources to check.'));
            return 0;
        }

        $failed = false;
        foreach ($sources as $source) {
            $name = OutputFormatter::escape($source['name']);
            try {
                $issuer = OidcProvider::discoverIssuer($source);
            } catch (\Exception $e) {
                $output->writeln('<error>' . $name . ' — ' . OutputFormatter::escape($e->getMessage()) . '</error>');
                $failed = true;
                continue;
            }
            if ($issuer !== $source['issuer']) {
                $output->writeln('<error>' . $name . ' — ' . sprintf(
                    __('Saved issuer %1$s differs from discovered issuer %2$s.'),
                    OutputFormatter::escape($source['issuer']),
                    OutputFormatter::escape($issuer)
                ) . '</error>');
                $failed = true;
                continue;
            }
            $output->writeln('<info>' . $name . ' — ' . __('Issuer URL matches.') . '</info>');
        }
        return $failed ? 1 : 0;
    }

    public function requiresUpToDateDb(): bool
    {
        return false;
    }
}
