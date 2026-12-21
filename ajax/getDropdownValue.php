<?php

/**
 * ---------------------------------------------------------------------
 * GLPI - Gestionnaire Libre de Parc Informatique
 * Copyright (C) 2015-2022 Teclib' and contributors.
 *
 * http://glpi-project.org
 *
 * based on GLPI - Gestionnaire Libre de Parc Informatique
 * Copyright (C) 2003-2014 by the INDEPNET Development Team.
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * GLPI is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * GLPI is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with GLPI. If not, see <http://www.gnu.org/licenses/>.
 * ---------------------------------------------------------------------
 */

/**
 * @since 0.85
 */

// Direct access to file
if (strpos($_SERVER['PHP_SELF'], "getDropdownValue.php")) {
    include('../inc/includes.php');
    header("Content-Type: application/json; charset=UTF-8");
    Html::header_nocache();
} elseif (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

Session::checkLoginUser();
// Empty arrays are omitted by jQuery when encoding form data.
$criteria = $_POST + ['entity_restrict' => -1, 'displaywith' => [], 'condition' => []];
if (!Session::validateIDOR($criteria, ['itemtype', 'entity_restrict', 'displaywith', 'condition'])) {
    http_response_code(403);
    exit;
}
$_POST['page'] = max(1, (int)($_POST['page'] ?? 1));
$_POST['page_limit'] = min(100, max(1, (int)($_POST['page_limit'] ?? 100)));
echo Dropdown::getDropdownValue($_POST);
