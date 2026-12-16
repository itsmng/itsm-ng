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

namespace tests\units;

use DbTestCase;
use Generator;

/* Test for inc/dropdown.class.php */

class Dropdown extends DbTestCase
{
    public function testExpandSelectGeneratesUserDropdownToken()
    {
        global $CFG_GLPI;

        $select = [
            'type' => 'select',
            'values' => [],
            'ajax' => [
                'url' => $CFG_GLPI['root_doc'] . '/ajax/getDropdownUsers.php',
                'data' => ['right' => 'own_ticket', 'entity_restrict' => '42'],
            ],
        ];
        \expandSelect($select);
        $data = $select['ajax']['data'] + ['itemtype' => 'User'];
        $this->boolean(\Session::validateIDOR($data))->isTrue();
        foreach (['right' => 'all', 'entity_restrict' => '-1', 'itemtype' => 'Group'] as $key => $value) {
            $this->boolean(\Session::validateIDOR(array_replace($data, [$key => $value])))->isFalse();
        }

        $token = $data['_idor_token'];
        \expandSelect($select);
        $this->string($select['ajax']['data']['_idor_token'])->isEqualTo($token);

        $select['ajax'] = ['url' => $CFG_GLPI['root_doc'] . '/ajax/getDropdownUsers.php'];
        \expandSelect($select);
        $this->boolean(\Session::validateIDOR($select['ajax']['data'] + ['itemtype' => 'User']))->isTrue();

        $select['ajax'] = ['url' => 'https://example.com/ajax/getDropdownUsers.php'];
        \expandSelect($select);
        $this->array($select['ajax'])->notHasKey('data');
    }

    public function testExpandSelectKeepsOnlySelectionsAndFilters()
    {
        $select = [
            'type' => 'select',
            'value' => [73, 74],
            'values' => [73 => 'Saved computer', 74 => 'Other saved computer'],
            'toadd' => [-1 => 'Inherited'],
            ...\getAjaxDropdownOptions(\Computer::class, [
                'entities_id' => 42,
                'is_recursive' => 1,
                'is_template' => 0,
            ], true, false, [90 => 90]),
        ];
        \expandSelect($select);
        $this->array($select['values'])->isIdenticalTo([
            -1 => 'Inherited', 73 => 'Saved computer', 74 => 'Other saved computer', 0 => \Dropdown::EMPTY_VALUE,
        ]);
        $data = $select['ajax']['data'];
        $this->integer($data['entity_restrict'])->isEqualTo(42);
        $this->array($data['used'])->isIdenticalTo([90]);
        $this->array($_SESSION['glpicondition'][$data['condition']])->isIdenticalTo(['is_template' => 0]);
        $before = $select;
        \expandSelect($select);
        $this->array($select)->isIdenticalTo($before);
    }

    public function testExpandSelectSupportsConditionKeysAndAliases()
    {
        $key = \Dropdown::addNewCondition(['is_active' => 1]);
        $select = \getAjaxDropdownOptions(\TaskTemplate::class, $key);
        \expandSelect($select);
        $this->array($select['values'])->isIdenticalTo([0 => \Dropdown::EMPTY_VALUE]);
        $this->array($_SESSION['glpicondition'][$select['ajax']['data']['condition']])->isIdenticalTo(['is_active' => 1]);

        $select = ['itemtype' => \SoftwareVersion::class, 'conditions' => ['softwares_id' => 15]];
        \expandSelect($select, ['entities_id' => 42]);
        $data = $select['ajax']['data'];
        $this->integer($data['entity_restrict'])->isEqualTo(42);
        $this->array($_SESSION['glpicondition'][$data['condition']])->isIdenticalTo(['softwares_id' => 15]);
    }

    public function testExpandUserSelectPreservesRightsAndEntityScope()
    {
        $rights = ['validate_incident', 'validate_request'];
        $select = \getAjaxUserDropdownOptions($rights, ['entities_id' => [42, 43]], false);
        \expandSelect($select, ['entities_id' => 99]);
        $data = $select['ajax']['data'];
        $this->array($select['values'])->isEmpty();
        $this->array($data['right'])->isIdenticalTo($rights);
        $this->string($data['entity_restrict'])->isEqualTo('[42,43]');
        $this->boolean(\Session::validateIDOR($data))->isTrue();

        $select = \getAjaxUserDropdownOptions('all');
        \expandSelect($select, ['entities_id' => 99]);
        $this->integer($select['ajax']['data']['entity_restrict'])->isEqualTo(-1);
    }

    public function testDirectSelectTemplatePreparesAjax()
    {
        require_once GLPI_ROOT . '/src/twig/twig.class.php';
        $twig = \Twig::load(GLPI_ROOT . '/templates', false);
        $html = $twig->render('macros/input.twig', [
            'type' => 'select',
            'name' => 'users_id',
            ...\getAjaxUserDropdownOptions('all'),
        ]);
        $this->integer(substr_count($html, '<option'))->isEqualTo(1);
        $this->string($html)->contains('getDropdownUsers.php')->contains('_idor_token');
    }

    public function testAjaxDropdownDefaultActions()
    {
        $profile = $_SESSION['glpiactiveprofile'] ?? [];
        try {
            foreach ([0 => [], READ => ['info'], READ | CREATE => ['info', 'add']] as $rights => $expected) {
                $_SESSION['glpiactiveprofile']['computer'] = $rights;
                $select = \getAjaxDropdownOptions(\Computer::class);
                \expandSelect($select);
                $this->array(array_keys($select['actions']))->isIdenticalTo($expected);
                $prepared = $select;
                \expandSelect($select);
                $this->array($select)->isIdenticalTo($prepared);
            }
            foreach ([[], ['custom' => ['info' => 'Custom action']]] as $actions) {
                $select = ['actions' => $actions] + \getAjaxDropdownOptions(\Computer::class);
                \expandSelect($select);
                $this->array($select['actions'])->isIdenticalTo($actions);
            }
            $_SESSION['glpiactiveprofile']['software'] = READ | CREATE;
            $select = \getAjaxDropdownOptions(\SoftwareVersion::class);
            \expandSelect($select);
            $this->array($select['actions'])->isEmpty();
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
    }

    public function testAjaxDropdownActionsRendering()
    {
        require_once GLPI_ROOT . '/src/twig/twig.class.php';
        $profile = $_SESSION['glpiactiveprofile'] ?? [];
        try {
            $_SESSION['glpiactiveprofile']['computer'] = READ | CREATE;
            $select = ['type' => 'select', 'name' => 'computers_id'] + \getAjaxDropdownOptions(\Computer::class);
            $twig = \Twig::load(GLPI_ROOT . '/templates', false);
            foreach (['macros/input.twig' => $select, 'macros/wrappedInput.twig' => ['title' => 'Computer', 'input' => $select]] as $template => $vars) {
                $html = $twig->render($template, $vars);
                $this->integer(substr_count($html, 'aria-label="Info"'))->isEqualTo(1);
                $this->integer(substr_count($html, 'aria-label="Add"'))->isEqualTo(1);
                $this->integer(substr_count($html, '<option'))->isEqualTo(1);
                $this->integer(substr_count($html, 'data-dropdown-group'))->isEqualTo(1);
                $document = new \DOMDocument();
                // DOMDocument uses an HTML4 parser and misreads closing tags in inline JavaScript.
                $markup = preg_replace('~<script\b[^>]*>.*?</script>~is', '', $html);
                $document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING);
                $this->integer((new \DOMXPath($document))->query('//select/../button')->length)->isEqualTo(2);
            }
            ob_start();
            \outputAjaxDropdownDefinition($select);
            $definition = json_decode(ob_get_clean(), true);
            $this->string($definition['actions_html'])->contains('aria-label="Info"')->contains('aria-label="Add"');
            $this->string($definition['ajax']['url'])->contains('getDropdownValue.php');

            $first = \getItemActionButtons(['add'], \Computer::class);
            $second = \getItemActionButtons(['add'], \Computer::class);
            $this->string($first['add']['onClick'])->isNotEqualTo($second['add']['onClick']);
            $_SESSION['glpiactiveprofile'][\DeviceCaseModel::$rightname] = READ | CREATE;
            $buttons = \getItemActionButtons(['add'], \DeviceCaseModel::class);
            $this->string($buttons['add']['modal_script'])->contains('itemtype=DeviceCaseModel&_in_modal=1');
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
    }

    public function testGetItemActionButtonsHonorsItemRights()
    {
        $_SESSION['glpiactiveprofile'][\RequestType::$rightname] = READ | CREATE;
        $buttons = \getItemActionButtons(['info', 'add'], \RequestType::class);
        $this->array($buttons)
           ->hasKey('info')
           ->hasKey('add');

        $_SESSION['glpiactiveprofile'][\RequestType::$rightname] = CREATE;
        $buttons = \getItemActionButtons(['info', 'add'], \RequestType::class);
        $this->array($buttons)
           ->notHasKey('info')
           ->hasKey('add');

        $_SESSION['glpiactiveprofile'][\RequestType::$rightname] = READ;
        $buttons = \getItemActionButtons(['info', 'add'], \RequestType::class);
        $this->array($buttons)
           ->hasKey('info')
           ->notHasKey('add');
    }

    public function testShowLanguages()
    {

        $opt = [ 'display_emptychoice' => true, 'display' => false ];
        $out = \Dropdown::showLanguages('dropfoo', $opt);
        $this->string($out)
           ->contains('name="dropfoo"')
           ->contains('value="" selected')
           ->notContains('value="0"')
           ->contains('value="fr_FR"');

        $opt = ['display' => false, 'value' => 'cs_CZ', 'rand' => '1234'];
        $out = \Dropdown::showLanguages('language', $opt);
        $this->string($out)
           ->notContains('value=""')
           ->notContains('value="0"')
           ->contains('name="language"')
           ->contains('id="dropdown_language1234')
           ->contains('value="cs_CZ" selected')
           ->contains('value="fr_FR"');
    }

    public function dataTestImport()
    {
        return [
              // input,             name,  message
              [ [ ],                '',    'missing name'],
              [ [ 'name' => ''],    '',    'empty name'],
              [ [ 'name' => ' '],   '',    'space name'],
              [ [ 'name' => ' a '], 'a',   'simple name'],
              [ [ 'name' => 'foo'], 'foo', 'simple name'],
        ];
    }

    /**
     * @dataProvider dataTestImport
     */
    public function testImport($input, $result, $msg)
    {
        $id = \Dropdown::import('UserTitle', $input);
        if ($result) {
            $this->integer((int)$id)->isGreaterThan(0);
            $ut = new \UserTitle();
            $this->boolean($ut->getFromDB($id))->isTrue();
            $this->string($ut->getField('name'))->isIdenticalTo($result);
        } else {
            $this->integer((int)$id)->isLessThan(0);
        }
    }

    public function dataTestTreeImport()
    {
        return [
              // input,                                  name,    completename, message
              [ [ ],                                     '',      '',           'missing name'],
              [ [ 'name' => ''],                          '',     '',           'empty name'],
              [ [ 'name' => ' '],                         '',     '',           'space name'],
              [ [ 'name' => ' a '],                       'a',    'a',          'simple name'],
              [ [ 'name' => 'foo'],                       'foo',  'foo',        'simple name'],
              [ [ 'completename' => 'foo > bar'],         'bar',  'foo > bar',  'two names'],
              [ [ 'completename' => ' '],                 '',     '',           'only space'],
              [ [ 'completename' => '>'],                 '',     '',           'only >'],
              [ [ 'completename' => ' > '],               '',     '',           'only > and spaces'],
              [ [ 'completename' => 'foo>bar'],           'bar',  'foo > bar',  'two names with no space'],
              [ [ 'completename' => '>foo>>bar>'],        'bar',  'foo > bar',  'two names with additional >'],
              [ [ 'completename' => ' foo >   > bar > '], 'bar',  'foo > bar',  'two names with garbage'],
        ];
    }

    /**
     * @dataProvider dataTestTreeImport
     */
    public function testTreeImport($input, $result, $complete, $msg)
    {
        $input['entities_id'] = getItemByTypeName('Entity', '_test_root_entity', true);
        $id = \Dropdown::import('Location', $input);
        if ($result) {
            $this->integer((int)$id, $msg)->isGreaterThan(0);
            $ut = new \Location();
            $this->boolean($ut->getFromDB($id))->isTrue();
            $this->string($ut->getField('name'))->isIdenticalTo($result);
            $this->string($ut->getField('completename'))->isIdenticalTo($complete);
        } else {
            $this->integer((int)$id)->isLessThanOrEqualTo(0);
        }
    }

    public function testGetDropdownName()
    {
        global $CFG_GLPI;

        $encoded_sep = \Toolbox::clean_cross_side_scripting_deep(' > ');

        $ret = \Dropdown::getDropdownName('not_a_known_table', 1);
        $this->string($ret)->isIdenticalTo('&nbsp;');

        $cat = getItemByTypeName('TaskCategory', '_cat_1');

        $subCat = getItemByTypeName('TaskCategory', '_subcat_1');

        // basic test returns string only
        $expected = $cat->fields['name'].$encoded_sep.$subCat->fields['name'];
        $ret = \Dropdown::getDropdownName('glpi_taskcategories', $subCat->getID());
        $this->string($ret)->isIdenticalTo($expected);

        // test of return with comments
        $expected = ['name'    => $cat->fields['name'].$encoded_sep.$subCat->fields['name'],
                          'comment' => "<span class='b'>Complete name</span>: ".$cat->fields['name'].$encoded_sep
                                      .$subCat->fields['name']."<br><span class='b'>&nbsp;Comments&nbsp;</span>"
                                      .$subCat->fields['comment']];
        $ret = \Dropdown::getDropdownName('glpi_taskcategories', $subCat->getID(), true);
        $this->array($ret)->isIdenticalTo($expected);

        // test of return without $tooltip
        $expected = ['name'    => $cat->fields['name'].$encoded_sep.$subCat->fields['name'],
                          'comment' => $subCat->fields['comment']];
        $ret = \Dropdown::getDropdownName('glpi_taskcategories', $subCat->getID(), true, true, false);
        $this->array($ret)->isIdenticalTo($expected);

        // test of return with translations
        $CFG_GLPI['translate_dropdowns'] = 1;
        $_SESSION["glpilanguage"] = \Session::loadLanguage('fr_FR');
        $_SESSION['glpi_dropdowntranslations'] = \DropdownTranslation::getAvailableTranslations($_SESSION["glpilanguage"]);
        $expected = ['name'    => 'FR - _cat_1' . $encoded_sep . 'FR - _subcat_1',
                          'comment' => 'FR - Commentaire pour sous-catégorie _subcat_1'];
        $ret = \Dropdown::getDropdownName('glpi_taskcategories', $subCat->getID(), true, true, false);
        // switch back to default language
        $_SESSION["glpilanguage"] = \Session::loadLanguage('en_GB');
        $this->array($ret)->isIdenticalTo($expected);

        ////////////////////////////////
        // test for other dropdown types
        ////////////////////////////////

        ///////////
        // Computer
        $computer = getItemByTypeName('Computer', '_test_pc01');
        $ret = \Dropdown::getDropdownName('glpi_computers', $computer->getID());
        $this->string($ret)->isIdenticalTo($computer->getName());

        $expected = ['name'    => $computer->getName(),
                          'comment' => $computer->fields['comment']];
        $ret = \Dropdown::getDropdownName('glpi_computers', $computer->getID(), true);
        $this->array($ret)->isIdenticalTo($expected);

        //////////
        // Contact
        $contact = getItemByTypeName('Contact', '_contact01_name');
        $expected = $contact->getName();
        $ret = \Dropdown::getDropdownName('glpi_contacts', $contact->getID());
        $this->string($ret)->isIdenticalTo($expected);

        // test of return with comments
        $expected = ['name'    => $contact->getName(),
                          'comment' => "Comment for contact _contact01_name<br><span class='b'>".
                                      "Phone: </span>0123456789<br><span class='b'>Phone 2: </span>0123456788<br><span class='b'>".
                                      "Mobile phone: </span>0623456789<br><span class='b'>Fax: </span>0123456787<br>".
                                      "<span class='b'>Email: </span>_contact01_firstname._contact01_name@glpi.com"];
        $ret = \Dropdown::getDropdownName('glpi_contacts', $contact->getID(), true);
        $this->array($ret)->isIdenticalTo($expected);

        // test of return without $tooltip
        $expected = ['name'    => $contact->getName(),
                          'comment' => $contact->fields['comment']];
        $ret = \Dropdown::getDropdownName('glpi_contacts', $contact->getID(), true, true, false);
        $this->array($ret)->isIdenticalTo($expected);

        ///////////
        // Supplier
        $supplier = getItemByTypeName('Supplier', '_suplier01_name');
        $expected = $supplier->getName();
        $ret = \Dropdown::getDropdownName('glpi_suppliers', $supplier->getID());
        $this->string($ret)->isIdenticalTo($expected);

        // test of return with comments
        $expected = ['name'    => $supplier->getName(),
                          'comment' => "Comment for supplier _suplier01_name<br><span class='b'>Phone: </span>0123456789<br>".
                                       "<span class='b'>Fax: </span>0123456787<br><span class='b'>Email: </span>info@_supplier01_name.com"];
        $ret = \Dropdown::getDropdownName('glpi_suppliers', $supplier->getID(), true);
        $this->array($ret)->isIdenticalTo($expected);

        // test of return without $tooltip
        $expected = ['name'    => $supplier->getName(),
                          'comment' => $supplier->fields['comment']];
        $ret = \Dropdown::getDropdownName('glpi_suppliers', $supplier->getID(), true, true, false);
        $this->array($ret)->isIdenticalTo($expected);

        ///////////
        // Netpoint
        $netpoint = getItemByTypeName('Netpoint', '_netpoint01');
        $location = getItemByTypeName('Location', '_location01');
        $expected = $netpoint->getName()." (".$location->getName().")";
        $ret = \Dropdown::getDropdownName('glpi_netpoints', $netpoint->getID());
        $this->string($ret)->isIdenticalTo($expected);

        // test of return with comments
        $expected = ['name'    => $expected,
                          'comment' => "Comment for netpoint _netpoint01"];
        $ret = \Dropdown::getDropdownName('glpi_netpoints', $netpoint->getID(), true);
        $this->array($ret)->isIdenticalTo($expected);

        // test of return without $tooltip
        $ret = \Dropdown::getDropdownName('glpi_netpoints', $netpoint->getID(), true, true, false);
        $this->array($ret)->isIdenticalTo($expected);

        ///////////
        // Budget
        $budget = getItemByTypeName('Budget', '_budget01');
        $expected = $budget->getName();
        $ret = \Dropdown::getDropdownName('glpi_budgets', $budget->getID());
        $this->string($ret)->isIdenticalTo($expected);

        // test of return with comments
        $expected = ['name'    =>  $budget->getName(),
                          'comment' => "Comment for budget _budget01<br><span class='b'>Location</span>: ".
                                         "_location01<br><span class='b'>Type</span>: _budgettype01<br><span class='b'>".
                                         "Start date</span>: 2016-10-18 <br><span class='b'>End date</span>: 2016-12-31 "];
        $ret = \Dropdown::getDropdownName('glpi_budgets', $budget->getID(), true);
        $this->array($ret)->isIdenticalTo($expected);

        // test of return without $tooltip
        $expected = ['name'    => $budget->getName(),
                          'comment' => $budget->fields['comment']];
        $ret = \Dropdown::getDropdownName('glpi_budgets', $budget->getID(), true, true, false);
        $this->array($ret)->isIdenticalTo($expected);
    }

    public function testGetDropdownNetpoint()
    {
        $netpoint = getItemByTypeName('Netpoint', '_netpoint01');
        $location = getItemByTypeName('Location', '_location01');
        $ret = \Dropdown::getDropdownNetpoint([], false);
        $this->array($ret)->hasKeys(['count', 'results'])->integer['count']->isIdenticalTo(1);
        $this->array($ret['results'])->isIdenticalTo([
           [
              'id'     => 0,
              'text'   => '-----'
           ], [
              'id'     => $netpoint->fields['id'],
              'text'   => $netpoint->getName() . ' (' . $location->getName() . ')',
              'title'  =>  $netpoint->getName() . ' - ' . $location->getName() . ' - ' . $netpoint->fields['comment']
           ]
        ]);
    }

    public function dataGetValueWithUnit()
    {
        return [
              [1,      'auto',        null, '1024 Kio'],
              [1,      'auto',        null, '1024 Kio'],
              [1025,   'auto',        null, '1 Gio'],
              [1,      'year',        null, '1 year'],
              [2,      'year',        null, '2 years'],
              [3,      '%',           null, '3%'],
              ['foo',  'bar',         null, 'foo bar'],
              [1,      'month',       null, '1 month'],
              [2,      'month',       null, '2 months'],
              ['any',  '',            null, 'any'],
              [1,      'day',         null, '1 day'],
              [2,      'day',         null, '2 days'],
              [1,      'hour',        null, '1 hour'],
              [2,      'hour',        null, '2 hours'],
              [1,      'minute',      null, '1 minute'],
              [2,      'minute',      null, '2 minutes'],
              [1,      'second',      null, '1 second'],
              [2,      'second',      null, '2 seconds'],
              [1,      'millisecond', null, '1 millisecond'],
              [2,      'millisecond', null, '2 milliseconds'],
              [10,     'bar',         null, '10 bar'],

              [3.3597, '%',           0,    '3%'],
              [3.3597, '%',           2,    '3.36%'],
              [3.3597, '%',           6,    '3.359700%'],
              [3579,   'day',         0,    '3&nbsp;579 days'],
        ];
    }

    /**
     * @dataProvider dataGetValueWithUnit
     */
    public function testGetValueWithUnit($input, $unit, $decimals, $expected)
    {
        $value = $decimals !== null
           ? \Dropdown::getValueWithUnit($input, $unit, $decimals)
           : \Dropdown::getValueWithUnit($input, $unit);
        $this->string($value)->isIdenticalTo($expected);
    }

    protected function getDropdownValueProvider()
    {
        return [
           [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'             => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'           => '_cat_1',
                             'level'          => 1,
                             'title'          => '_cat_1 - Comment for category _cat_1',
                             'selection_text' => '_cat_1',
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 2
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'searchText'            => 'subcat'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'     => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'   => '_cat_1',
                             'level'  => 1,
                             'disabled' => true
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 1
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 1,
                 'emptylabel'            => 'EEEEEE',
                 'itemtype'              => 'TaskCategory'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id'        => 0,
                       'text'      => 'EEEEEE'
                    ],
                    1 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'             => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'           => '_cat_1',
                             'level'          => 1,
                             'title'          => '_cat_1 - Comment for category _cat_1',
                             'selection_text' => '_cat_1',
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 2
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'used'                  => [getItemByTypeName('TaskCategory', '_cat_1', true)]
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'     => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'   => '_cat_1',
                             'level'  => 1,
                             'disabled' => true
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 1
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'Computer',
                 'entity_restrict'       => getItemByTypeName('Entity', '_test_child_2', true)
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'text'      => 'Root entity > _test_root_entity > _test_child_2',
                       'children'  => [
                          0 => [
                             'id'     => getItemByTypeName('Computer', '_test_pc21', true),
                             'text'   => '_test_pc21',
                             'title'  => '_test_pc21',
                          ],
                          1 => [
                             'id'     => getItemByTypeName('Computer', '_test_pc22', true),
                             'text'   => '_test_pc22',
                             'title'  => '_test_pc22',
                          ]
                       ]
                    ]
                 ],
                 'count'     => 2
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'Computer',
                 'entity_restrict'       => '[' . getItemByTypeName('Entity', '_test_child_2', true) .']'
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'text'      => 'Root entity > _test_root_entity > _test_child_2',
                       'children'  => [
                          0 => [
                             'id'     => getItemByTypeName('Computer', '_test_pc21', true),
                             'text'   => '_test_pc21',
                             'title'  => '_test_pc21',
                          ],
                          1 => [
                             'id'     => getItemByTypeName('Computer', '_test_pc22', true),
                             'text'   => '_test_pc22',
                             'title'  => '_test_pc22',
                          ]
                       ]
                    ]
                 ],
                 'count'     => 2
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'Computer',
                 'entity_restrict'       => getItemByTypeName('Entity', '_test_child_2', true),
                 'searchText'            => '22'
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'text'      => 'Root entity > _test_root_entity > _test_child_2',
                       'children'  => [
                          0 => [
                             'id'     => getItemByTypeName('Computer', '_test_pc22', true),
                             'text'   => '_test_pc22',
                             'title'  => '_test_pc22',
                          ]
                       ]
                    ]
                 ],
                 'count'     => 1
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'searchText'            => 'subcat',
                 'toadd'                 => ['key' => 'value']
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id'     => 'key',
                       'text'   => 'value'
                    ],
                    1 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'     => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'   => '_cat_1',
                             'level'  => 1,
                             'disabled' => true
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 1
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'searchText'            => 'subcat'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_cat_1 > _subcat_1',
                             'level'          => 0,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 1
              ],
              'session_params' => [
                 'glpiuse_flat_dropdowntree' => true
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'             => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'           => '_cat_1',
                             'level'          => 0,
                             'title'          => '_cat_1 - Comment for category _cat_1',
                             'selection_text' => '_cat_1',
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_cat_1 > _subcat_1',
                             'level'          => 0,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 2
              ],
              'session_params' => [
                 'glpiuse_flat_dropdowntree' => true
              ]
           ], [
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'searchText'            => 'subcat',
                 'permit_select_parent'  => true
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'             => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'           => '_cat_1',
                             'level'          => 1,
                             'title'          => '_cat_1 - Comment for category _cat_1',
                             'selection_text' => '_cat_1',
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 1
              ]
           ], [
              // search using id on CommonTreeDropdown but without "glpiis_ids_visible" set to true -> no results
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'searchText'            => getItemByTypeName('TaskCategory', '_subcat_1', true),
              ],
              'expected'  => [
                 'results' => [
                 ],
                 'count' => 0
              ],
              'session_params' => [
                 'glpiis_ids_visible' => false
              ]
           ], [
              // search using id on CommonTreeDropdown with "glpiis_ids_visible" set to true -> results
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'TaskCategory',
                 'searchText'            => getItemByTypeName('TaskCategory', '_subcat_1', true),
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text'      => 'Root entity',
                       'children'  => [
                          0 => [
                             'id'             => getItemByTypeName('TaskCategory', '_cat_1', true),
                             'text'           => '_cat_1',
                             'level'          => 1,
                             'disabled'       => true
                          ],
                          1 => [
                             'id'             => getItemByTypeName('TaskCategory', '_subcat_1', true),
                             'text'           => '_subcat_1 (' . getItemByTypeName('TaskCategory', '_subcat_1', true) . ')',
                             'level'          => 2,
                             'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                             'selection_text' => '_cat_1 > _subcat_1',
                          ]
                       ]
                    ]
                 ],
                 'count' => 1
              ],
              'session_params' => [
                 'glpiis_ids_visible' => true
              ]
           ], [
              // search using id on "not a CommonTreeDropdown" but without "glpiis_ids_visible" set to true -> no results
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'DocumentType',
                 'searchText'            => getItemByTypeName('DocumentType', 'markdown', true),
              ],
              'expected'  => [
                 'results' => [
                 ],
                 'count' => 0
              ],
              'session_params' => [
                 'glpiis_ids_visible' => false
              ]
           ], [
              // search using id on "not a CommonTreeDropdown" with "glpiis_ids_visible" set to true -> results
              'params' => [
                 'display_emptychoice'   => 0,
                 'itemtype'              => 'DocumentType',
                 'searchText'            => getItemByTypeName('DocumentType', 'markdown', true),
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id'             => getItemByTypeName('DocumentType', 'markdown', true),
                       'text'           => 'markdown (' . getItemByTypeName('DocumentType', 'markdown', true) . ')',
                       'title'          => 'markdown',
                    ]
                 ],
                 'count' => 1
              ],
              'session_params' => [
                 'glpiis_ids_visible' => true
              ]
           ], [
              'params' => [
                 'display_emptychoice' => 0,
                 'itemtype'            => 'ComputerModel',
              ],
              'expected'  => [
                 'results'   => [
                    [
                       'id'     => getItemByTypeName('ComputerModel', '_test_computermodel_1', true),
                       'text'   => '_test_computermodel_1 - CMP_ADEAF5E1',
                       'title'  => '_test_computermodel_1 - CMP_ADEAF5E1',
                    ],
                    [
                       'id'     => getItemByTypeName('ComputerModel', '_test_computermodel_2', true),
                       'text'   => '_test_computermodel_2 - CMP_567AEC68',
                       'title'  => '_test_computermodel_2 - CMP_567AEC68',
                    ]
                 ],
                 'count'     => 2
              ]
           ], [
              'params' => [
                 'display_emptychoice' => 0,
                 'itemtype'            => 'ComputerModel',
                 'searchText'          => 'CMP_56',
              ],
              'expected'  => [
                 'results'   => [
                    [
                       'id'     => getItemByTypeName('ComputerModel', '_test_computermodel_2', true),
                       'text'   => '_test_computermodel_2 - CMP_567AEC68',
                       'title'  => '_test_computermodel_2 - CMP_567AEC68',
                    ]
                 ],
                 'count'     => 1
              ]
           ],
        ];
    }

    /**
     * @dataProvider getDropdownValueProvider
     */
    public function testGetDropdownValue($params, $expected, $session_params = [])
    {
        $this->login();

        $bkp_params = [];
        //set session params if any
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($_SESSION[$param])) {
                    $bkp_params[$param] = $_SESSION[$param];
                }
                $_SESSION[$param] = $value;
            }
        }

        $params['_idor_token'] = $this->generateIdor($params);

        $result = \Dropdown::getDropdownValue($params, false);
        unset($result['pagination']);
        array_walk_recursive(
            $result,
            static function (&$value, $key) {
                if ($key === 'text' && is_string($value)) {
                    $value = preg_replace('/^(?:&nbsp;)+>\s*&nbsp;/', '', $value);
                }
            }
        );

        //reset session params before executing test
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($bkp_params[$param])) {
                    $_SESSION[$param] = $bkp_params[$param];
                } else {
                    unset($_SESSION[$param]);
                }
            }
        }

        $this->array($result)->isEqualTo($expected);
    }

    protected function getDropdownConnectProvider()
    {
        $encoded_sep = \Toolbox::clean_cross_side_scripting_deep('>');

        return [
           [
              'params'    => [
                 'fromtype'  => 'Computer',
                 'itemtype'  => 'Printer'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id' => 0,
                       'text' => '-----',
                    ],
                    1 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_all', true),
                             'text'   => '_test_printer_all',
                          ],
                          1 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_ent0', true),
                             'text'   => '_test_printer_ent0',
                          ]
                       ]
                    ],
                    2 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity {$encoded_sep} _test_child_1",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_ent1', true),
                             'text'   => '_test_printer_ent1',
                          ]
                       ]
                    ],
                    3 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity {$encoded_sep} _test_child_2",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_ent2', true),
                             'text'   => '_test_printer_ent2',
                          ]
                       ]
                    ]
                 ]
              ]
           ], [
              'params'    => [
                 'fromtype'  => 'Computer',
                 'itemtype'  => 'Printer',
                 'used'      => [
                    'Printer' => [
                       getItemByTypeName('Printer', '_test_printer_ent0', true),
                       getItemByTypeName('Printer', '_test_printer_ent2', true)
                    ]
                 ]
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id' => 0,
                       'text' => '-----',
                    ],
                    1 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_all', true),
                             'text'   => '_test_printer_all',
                          ]
                       ]
                    ],
                    2 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity {$encoded_sep} _test_child_1",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_ent1', true),
                             'text'   => '_test_printer_ent1',
                          ]
                       ]
                    ]
                 ]
              ]
           ], [
              'params'    => [
                 'fromtype'     => 'Computer',
                 'itemtype'     => 'Printer',
                 'searchText'   => 'ent0'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_ent0', true),
                             'text'   => '_test_printer_ent0',
                          ]
                       ]
                    ]
                 ]
              ]
           ], [
              'params'    => [
                 'fromtype'     => 'Computer',
                 'itemtype'     => 'Printer',
                 'searchText'   => 'ent0'
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'text' => "Root entity {$encoded_sep} _test_root_entity",
                       'children' => [
                          0 => [
                             'id'     => getItemByTypeName('Printer', '_test_printer_ent0', true),
                             'text'   => '_test_printer_ent0 (' .getItemByTypeName('Printer', '_test_printer_ent0', true) . ')',
                          ]
                       ]
                    ]
                 ]
              ],
              'session_params' => [
                 'glpiis_ids_visible' => true
              ]
           ]
        ];
    }

    /**
     * @dataProvider getDropdownConnectProvider
     */
    public function testGetDropdownConnect($params, $expected, $session_params = [])
    {
        $this->login();

        $bkp_params = [];
        //set session params if any
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($_SESSION[$param])) {
                    $bkp_params[$param] = $_SESSION[$param];
                }
                $_SESSION[$param] = $value;
            }
        }

        $params['_idor_token'] = $this->generateIdor($params);

        $result = \Dropdown::getDropdownConnect($params, false);

        //reset session params before executing test
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($bkp_params[$param])) {
                    $_SESSION[$param] = $bkp_params[$param];
                } else {
                    unset($_SESSION[$param]);
                }
            }
        }

        $this->array($result)->isIdenticalTo($expected);
    }

    protected function getDropdownNumberProvider()
    {
        return [
           [
              'params'    => [],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'id'     => 1,
                       'text'   => '1'
                    ],
                    1 => [
                       'id'     => 2,
                       'text'   => '2'
                    ],
                    2 => [
                       'id'     => 3,
                       'text'   => '3'
                    ],
                    3 => [
                       'id'     => 4,
                       'text'   => '4'
                    ],
                    4 => [
                       'id'     => 5,
                       'text'   => '5'
                    ],
                    5 => [
                       'id'     => 6,
                       'text'   => '6'
                    ],
                    6 => [
                       'id'     => 7,
                       'text'   => '7'
                    ],
                    7 => [
                       'id'     => 8,
                       'text'   => '8'
                    ],
                    8 => [
                       'id'     => 9,
                       'text'   => '9'
                    ],
                    9 => [
                       'id'     => 10,
                       'text'   => '10'
                    ]
                 ],
                 'count'     => 10
              ]
           ], [
              'params'    => [
                 'min'    => 10,
                 'max'    => 30,
                 'step'   => 10
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'id'     => 10,
                       'text'   => '10'
                    ],
                    1 => [
                       'id'     => 20,
                       'text'   => '20'
                    ],
                    2 => [
                       'id'     => 30,
                       'text'   => '30'
                    ]
                 ],
                 'count'     => 3
              ]
           ], [
              'params'    => [
                 'min'    => 10,
                 'max'    => 30,
                 'step'   => 10,
                 'used'   => [20]
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'id'     => 10,
                       'text'   => '10'
                    ],
                    1 => [
                       'id'     => 30,
                       'text'   => '30'
                    ]
                 ],
                 'count'     => 2
              ]
           ], [
              'params'    => [
                 'min'    => 10,
                 'max'    => 30,
                 'step'   => 10,
                 'used'   => [20],
                 'toadd'  => [5 => 'five']
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'id'     => 5,
                       'text'   => 'five'
                    ],
                    1 => [
                       'id'     => 10,
                       'text'   => '10'
                    ],
                    2 => [
                       'id'     => 30,
                       'text'   => '30'
                    ]
                 ],
                 'count'     => 2
              ]
           ], [
              'params'    => [
                 'min'    => 10,
                 'max'    => 30,
                 'step'   => 10,
                 'used'   => [20],
                 'unit'   => 'second'
              ],
              'expected'  => [
                 'results'   => [
                    0 => [
                       'id'     => 10,
                       'text'   => '10 seconds'
                    ],
                    1 => [
                       'id'     => 30,
                       'text'   => '30 seconds'
                    ]
                 ],
                 'count'     => 2
              ]
           ]
        ];
    }

    /**
     * @dataProvider getDropdownNumberProvider
     */
    public function testGetDropdownNumber($params, $expected)
    {
        global $CFG_GLPI;
        $orig_max = $CFG_GLPI['dropdown_max'];
        $CFG_GLPI['dropdown_max'] = 10;
        $result = \Dropdown::getDropdownNumber($params, false);
        $CFG_GLPI['dropdown_max'] = $orig_max;
        $this->array($result)->isIdenticalTo($expected);
    }

    public function testShowNumberInitializesAjaxDropdown()
    {
        $output = \Dropdown::showNumber(
            'warranty_duration',
            [
              'display' => false,
              'min'     => 0,
              'max'     => 120,
              'unit'    => 'month',
              'toadd'   => [-1 => 'Forever'],
            ]
        );

        $this->string($output)
           ->contains('getDropdownNumber.php')
           ->contains('select.select2')
           ->contains("type: 'POST'")
           ->contains('searchText')
           ->contains('"max":120')
           ->contains('0 months');
    }

    protected function getDropdownUsersProvider()
    {
        return [
           [
              'params'    => [],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id'     => 0,
                       'text'   => '-----',
                    ],
                    1 => [
                       'id'     => (int)getItemByTypeName('User', '_test_user', true),
                       'text'   => '_test_user',
                       'title'  => '_test_user - _test_user',
                    ],
                    2 => [
                       'id'     => (int)getItemByTypeName('User', 'itsm', true),
                       'text'   => 'itsm',
                       'title'  => 'itsm - itsm',
                    ],
                    3 => [
                       'id'     => (int)getItemByTypeName('User', 'normal', true),
                       'text'   => 'normal',
                       'title'  => 'normal - normal',
                    ],
                    4 => [
                       'id'     => (int)getItemByTypeName('User', 'post-only', true),
                       'text'   => 'post-only',
                       'title'  => 'post-only - post-only',
                    ],
                    5 => [
                       'id'     => (int)getItemByTypeName('User', 'tech', true),
                       'text'   => 'tech',
                       'title'  => 'tech - tech',
                    ]
                 ],
                 'count' => 5,
                 'pagination' => ['more' => false]
              ]
           ], [
              'params'    => [
                 'used'   => [
                    getItemByTypeName('User', 'itsm', true),
                    getItemByTypeName('User', 'tech', true)
                 ]
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id'     => 0,
                       'text'   => '-----',
                    ],
                    1 => [
                       'id'     => (int)getItemByTypeName('User', '_test_user', true),
                       'text'   => '_test_user',
                       'title'  => '_test_user - _test_user',
                    ],
                    2 => [
                       'id'     => (int)getItemByTypeName('User', 'normal', true),
                       'text'   => 'normal',
                       'title'  => 'normal - normal',
                    ],
                    3 => [
                       'id'     => (int)getItemByTypeName('User', 'post-only', true),
                       'text'   => 'post-only',
                       'title'  => 'post-only - post-only',
                    ]
                 ],
                 'count' => 3,
                 'pagination' => ['more' => false]
              ]
           ], [
              'params'    => [
                 'all'    => true,
                 'used'   => [
                    getItemByTypeName('User', 'itsm', true),
                    getItemByTypeName('User', 'tech', true),
                    getItemByTypeName('User', 'normal', true),
                    getItemByTypeName('User', 'post-only', true)
                 ]
              ],
              'expected'  => [
                 'results' => [
                    0 => [
                       'id'     => 0,
                       'text'   => 'All',
                    ],
                    1 => [
                       'id'     => (int)getItemByTypeName('User', '_test_user', true),
                       'text'   => '_test_user',
                       'title'  => '_test_user - _test_user',
                    ]
                 ],
                 'count' => 1,
                 'pagination' => ['more' => false]
              ]
           ]
        ];
    }

    /**
     * @dataProvider getDropdownUsersProvider
     */
    public function testGetDropdownUsers($params, $expected)
    {
        $this->login();

        $params['_idor_token'] = \Session::getNewIDORToken('User');
        $result = \Dropdown::getDropdownUsers($params, false);
        $this->array($result)->isIdenticalTo($expected);
    }

    public function testItemDropdownPagination()
    {
        $this->login();
        foreach ([\Computer::class, \User::class] as $itemtype) {
            $params = [
                'itemtype' => $itemtype,
                'display_emptychoice' => false,
                'page_limit' => 1,
                'page' => 1,
            ];
            $first = \Dropdown::getDropdownValue($params, false);
            $this->boolean($first['pagination']['more'])->isTrue();

            $params['page'] = 2;
            $second = \Dropdown::getDropdownValue($params, false);
            $this->integer($second['count'])->isEqualTo(1);
            $firstItem = $first['results'][0]['children'][0] ?? $first['results'][0];
            $secondItem = $second['results'][0]['children'][0] ?? $second['results'][0];
            $this->variable($secondItem['id'])->isNotEqualTo($firstItem['id']);
        }
    }

    /**
     * Test getDropdownValue with paginated results on
     * an CommonTreeDropdown
     *
     * @return void
     */
    public function testGetDropdownValuePaginate()
    {
        //let's add some content in Locations
        $location = new \Location();
        for ($i = 0; $i <= 20; ++$i) {
            $this->integer(
                (int)$location->add([
                  'name'   => "Test location $i"
            ])
            )->isGreaterThan(0);
        }

        $post = [
           'itemtype'              => $location::getType(),
           'display_emptychoice'   => true,
           'entity_restrict'       => 0,
           'page'                  => 1,
           'page_limit'            => 10,
           '_idor_token'           => \Session::getNewIDORToken($location::getType())
        ];
        $values = \Dropdown::getDropdownValue($post);
        $values = (array)json_decode($values);

        $this->array($values)
           ->integer['count']->isEqualTo(10)
           ->array['results'];
        $this->array($values)->hasKey('pagination');

        $results = (array)$values['results'];
        $this->integer(count($results))->isGreaterThanOrEqualTo(2);
        $this->array((array)$results[0])
           ->isIdenticalTo([
              'id'     => 0,
              'text'   => '-----'
           ]);

        $list_results = [];
        foreach ($results as $result) {
            if (is_object($result) && isset($result->children)) {
                $list_results = (array)$result;
                break;
            }
        }
        $this->array($list_results)
           ->string['text']->contains('Root entity');
        $this->integer(count($list_results))->isGreaterThanOrEqualTo(2);

        $children = (array)$list_results['children'];
        $this->array($children)->hasSize(10);
        $this->array((array)$children[0])
           ->hasKeys([
              'id',
              'text',
              'level',
              'title',
              'selection_text'
           ]);

        $post['page'] = 2;
        $values = \Dropdown::getDropdownValue($post);
        $values = (array)json_decode($values);

        $this->array($values)
           ->integer['count']->isEqualTo(10);

        $this->array($values['results'])->hasSize(10);
        $this->array((array)$values['results'][0])
           ->hasKeys([
              'id',
              'text',
              'level',
              'title',
              'selection_text'
           ]);

        //use a string condition
        // Put condition in session and post its key
        $condition = ['name' => ['LIKE', "%3%"]];
        $condition_key = sha1(serialize($condition));
        $_SESSION['glpicondition'][$condition_key] = $condition;
        $post = [
           'itemtype'              => $location::getType(),
           'condition'             => $condition_key,
           'display_emptychoice'   => true,
           'entity_restrict'       => 0,
           'page'                  => 1,
           'page_limit'            => 10,
           '_idor_token'           => \Session::getNewIDORToken($location::getType())
        ];
        $values = \Dropdown::getDropdownValue($post);
        $values = (array)json_decode($values);

        $this->array($values)
           ->integer['count']->isEqualTo(2)
           ->array['results'];
        $this->integer(count((array)$values['results']))->isGreaterThanOrEqualTo(2);

        //use a condition that does not exists in session
        $post = [
           'itemtype'              => $location::getType(),
           'condition'             => 'not_in_session',
           'display_emptychoice'   => true,
           'entity_restrict'       => 0,
           'page'                  => 1,
           'page_limit'            => 10,
           '_idor_token'           => \Session::getNewIDORToken($location::getType())
        ];
        $values = \Dropdown::getDropdownValue($post);
        $values = (array)json_decode($values);

        $this->array($values)
           ->integer['count']->isEqualTo(10)
           ->array['results'];
        $this->integer(count((array)$values['results']))->isGreaterThanOrEqualTo(2);

    }

    private function generateIdor(array $params = [])
    {
        $idor_add_params = [];
        if (isset($params['entity_restrict'])) {
            $idor_add_params['entity_restrict'] = $params['entity_restrict'];
        }
        return \Session::getNewIDORToken(($params['itemtype'] ?? ''), $idor_add_params);
    }

    /**
     * Data provider for testDropdownNumber
     *
     * @return Generator
     */
    protected function testDropdownNumberProvider(): Generator
    {
        yield [
           'params' => [
              'min'  => 1,
              'max'  => 4,
              'step' => 1,
              'unit' => "",
           ],
           'expected' => [1, 2, 3, 4]
        ];

        yield [
           'params' => [
              'min'  => 1,
              'max'  => 4,
              'step' => 0.5,
              'unit' => "",
           ],
           'expected' => [1, 1.5, 2, 2.5, 3, 3.5, 4]
        ];

        yield [
           'params' => [
              'min'  => 1,
              'max'  => 4,
              'step' => 2,
              'unit' => "",
           ],
           'expected' => [1, 3]
        ];

        yield [
           'params' => [
              'min'  => 1,
              'max'  => 4,
              'step' => 2.5,
              'unit' => "",
           ],
           'expected' => [1, 3.5]
        ];

        yield [
           'params' => [
              'min'  => 1,
              'max'  => 4,
              'step' => 5.5,
              'unit' => "",
           ],
           'expected' => [1]
        ];
    }

    /**
     * Tests for Dropdown::DropdownNumber()
     *
     * @dataprovider testDropdownNumberProvider
     *
     * @param array $params
     * @param array $expected
     *
     * @return void
     */
    public function testDropdownNumber(array $params, array $expected): void
    {
        $params['display'] = false;

        $data = \Dropdown::getDropdownNumber($params, false);
        $this->array($data)->hasKey("results");
        $this->array($data['results'])->hasSize(count($expected));
        $this->integer($data['count'])->isEqualTo(count($expected));

        foreach ($data['results'] as $key => $dropdown_entry) {
            $this->array($dropdown_entry)->hasKeys(["id", "text"]);

            $numeric_text_value = floatval($dropdown_entry['text']);
            $this->variable($dropdown_entry['id'])->isEqualTo($numeric_text_value);

            $this->variable($dropdown_entry['id'])->isEqualTo($expected[$key]);
        }
    }
}
