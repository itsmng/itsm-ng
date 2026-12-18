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

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 *  GLPIPDF class extends TCPDF
 *
 *  @since 0.85
**/
class GLPIPDF extends TCPDF
{
    private $total_count;

    /**
     * Page header
     *
     * @see TCPDF::Header()
    **/
    public function Header()
    {
        // Title
        $this->Cell(0, 15, $this->getHeaderData()['title'], 0, false, 'C', 0, '', 0, false, 'M', 'M');
    }


    /**
     * Page footer
     *
     * @see TCPDF::Footer()
    **/
    public function Footer()
    {

        // Position at 15 mm from bottom
        $this->SetY(-15);
        $text = "ITSM-NG PDF export - " . Html::convDate(date("Y-m-d"));
        if ($this->total_count != null) {
            $text .= " - " . sprintf(_n('%s item', '%s items', $this->total_count), $this->total_count);
        }
        $text .= " - " . $this->getAliasNumPage() . "/" . $this->getAliasNbPages();

        // Page number
        $this->Cell(0, 10, $text, 0, false, 'C', 0, '', 0, false, 'T', 'M');
    }


    private static function getFontFiles(): array
    {
        $files = [];
        $path = Composer\InstalledVersions::getInstallPath('tecnickcom/tc-lib-pdf-font') . '/target/fonts';
        foreach (glob($path . '/*/*.json') as $file) {
            $files[basename($file, '.json')] = $file;
        }
        return $files;
    }

    public static function resolveFont(?string $font): string
    {
        // Preferences saved with TCPDF 6 may refer to a discontinued font.
        return isset(self::getFontFiles()[$font]) ? $font : 'helvetica';
    }

    /**
     * Get the list of available fonts
     *
     * @return array of "filename" => "font name"
    **/
    public static function getFontList()
    {

        $list = [];
        $files = self::getFontFiles();
        foreach ($files as $font => $file) {
            // Hide style variants when the regular family is available.
            $family = preg_replace('/(bi|b|i)$/', '', $font);
            if ($family !== $font && isset($files[$family])) {
                continue;
            }

            $info = json_decode(file_get_contents($file), true);
            if (isset($info['name'])) {
                $list[$font] = $info['type'] === 'cidfont0'
                    ? sprintf(__('%1$s (%2$s)'), $info['name'], $font)
                    : $info['name'];
            }
        }
        return $list;
    }

    /**
     * Set total results count
     *
     * @param integer $count Total number of results
     *
     * @return GLPIPDF
     */
    public function setTotalCount($count)
    {
        $this->total_count = $count;
        return $this;
    }
}
