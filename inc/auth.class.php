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

use Glpi\Event;
use Glpi\Toolbox\URL;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 *  Identification class used to login
 */
class Auth extends CommonGLPI
{
    public static $rightname = 'config';

    /** @var array Array of errors */
    private $errors = [];
    /** @var User User class variable */
    public $user;
    /** @var int External authentication variable */
    public $extauth = 0;
    /** @var array External authentication methods */
    public $authtypes;
    /** @var int Indicates if the user is authenticated or not */
    public $auth_succeded = 0;
    /** @var int Indicates if the user is already present in database */
    public $user_present = 0;
    /** @var int Indicates if the user password expired */
    public $password_expired = false;

    /**
     * Indicated if user was found in the directory.
     * @var boolean
     */
    public $user_found = false;

    /** @var resource|boolean LDAP connection descriptor */
    public $ldap_connection;
    /** @var bool Store user LDAP dn */
    public $user_dn = false;

    public const DB_GLPI  = 1;
    public const MAIL     = 2;
    public const LDAP     = 3;
    public const EXTERNAL = 4;
    public const CAS      = 5;
    public const X509     = 6;
    public const API      = 7;
    public const COOKIE   = 8;
    public const NOT_YET_AUTHENTIFIED = 0;

    public const USER_DOESNT_EXIST       = 0;
    public const USER_EXISTS_WITH_PWD    = 1;
    public const USER_EXISTS_WITHOUT_PWD = 2;

    /**
     * Constructor
     *
     * @return void
     */
    public function __construct()
    {
        $this->user = new User();
    }


    public static function getMenuContent()
    {

        $menu = [];
        if (Config::canUpdate()) {
            $menu['title']                              = __('Authentication');
            $menu['page']                               = '/front/setup.auth.php';
            $menu['icon']                               = self::getIcon();

            $menu['options']['ldap']['title']           = AuthLDAP::getTypeName(Session::getPluralNumber());
            $menu['options']['ldap']['page']            = AuthLDAP::getSearchURL(false);
            $menu['options']['ldap']['links']['search'] = AuthLDAP::getSearchURL(false);
            $menu['options']['ldap']['links']['add']    = AuthLDAP::getFormURL(false);

            $menu['options']['imap']['title']           = AuthMail::getTypeName(Session::getPluralNumber());
            $menu['options']['imap']['page']            = AuthMail::getSearchURL(false);
            $menu['options']['imap']['links']['search'] = AuthMail::getSearchURL(false);
            $menu['options']['imap']['links']['add']    = AuthMail::getFormURL(false);

            $menu['options']['oidc']['title']           = OidcProvider::getTypeName();
            $menu['options']['oidc']['page']            = '/front/auth.oidc.php';
            $menu['options']['oidc']['links']['add']    = '/front/auth.oidc.form.php';

            $menu['options']['others']['title']         = __('Others');
            $menu['options']['others']['page']          = '/front/auth.others.php';

            $menu['options']['settings']['title']       = __('Setup');
            $menu['options']['settings']['page']        = '/front/auth.settings.php';
        }
        if (count($menu)) {
            return $menu;
        }
        return false;
    }

    /**
     * Check user existence in DB
     *
     * @global DBmysql $DB
     * @param  array   $options conditions : array('name'=>'glpi')
     *                                    or array('email' => 'test at test.com')
     *
     * @return integer {@link Auth::USER_DOESNT_EXIST}, {@link Auth::USER_EXISTS_WITHOUT_PWD} or {@link Auth::USER_EXISTS_WITH_PWD}
     */
    public function userExists($options = [])
    {
        global $DB;

        $result = $DB->request(
            'glpi_users',
            [
              'WHERE'    => $options,
              'LEFT JOIN' => ['glpi_useremails' => ['FKEY' => [
                 'glpi_users'      => 'id',
                 'glpi_useremails' => 'users_id'
              ]]]
            ]
        );
        // Check if there is a row
        if ($result->numrows() == 0) {
            $this->addToError(__('Incorrect username or password'));
            return self::USER_DOESNT_EXIST;
        } else {
            // Get the first result...
            $row = $result->next();

            // Check if we have a password...
            if (empty($row['password'])) {
                //If the user has an LDAP DN, then store it in the Auth object
                if ($row['user_dn']) {
                    $this->user_dn = $row['user_dn'];
                }
                return self::USER_EXISTS_WITHOUT_PWD;
            }
            return self::USER_EXISTS_WITH_PWD;
        }
    }

    /**
     * Try a IMAP/POP connection
     *
     * @param string $host  IMAP/POP host to connect
     * @param string $login Login to try
     * @param string $pass  Password to try
     *
     * @return boolean connection success
     */
    public function connection_imap($host, $login, $pass)
    {

        // we prevent some delay...
        if (empty($host)) {
            return false;
        }

        $oldlevel = error_reporting(16);
        // No retry (avoid lock account when password is not correct)
        try {
            $config = Toolbox::parseMailServerConnectString($host, false, false);

            $ssl = false;
            if ($config['ssl']) {
                $ssl = 'SSL';
            }
            if ($config['tls']) {
                $ssl = 'TLS';
            }

            $protocol = Toolbox::getMailServerProtocolInstance($config['type'], false);
            if ($protocol === null) {
                throw new \RuntimeException(sprintf(__('Unsupported mail server type:%s.'), $config['type']));
            }
            if ($config['validate-cert'] === false) {
                $protocol->setNoValidateCert(true);
            }
            $protocol->connect(
                $config['address'],
                $config['port'],
                $ssl
            );

            return $protocol->login($login, $pass);
        } catch (\Exception $e) {
            $this->addToError($e->getMessage());
            return false;
        } finally {
            error_reporting($oldlevel);
        }

        return false;
    }

    /**
     * Find a user in a LDAP and return is BaseDN
     * Based on GRR auth system
     *
     * @param string $ldap_method ldap_method array to use
     * @param string $login       User Login
     * @param string $password    User Password
     *
     * @return string basedn of the user / false if not founded
     */
    public function connection_ldap($ldap_method, $login, $password)
    {

        // we prevent some delay...
        if (empty($ldap_method['host'])) {
            return false;
        }

        $this->ldap_connection   = AuthLDAP::tryToConnectToServer($ldap_method, $login, $password);
        $this->user_found = false;

        if ($this->ldap_connection) {
            $params = [
               'method' => AuthLDAP::IDENTIFIER_LOGIN,
               'fields' => [
                  AuthLDAP::IDENTIFIER_LOGIN => $ldap_method['login_field'],
               ],
            ];
            if (!empty($ldap_method['sync_field'])) {
                $params['fields']['sync_field'] = $ldap_method['sync_field'];
            }
            try {
                $infos = AuthLDAP::searchUserDn($this->ldap_connection, [
                   'basedn'            => $ldap_method['basedn'],
                   'login_field'       => $ldap_method['login_field'],
                   'search_parameters' => $params,
                   'user_params'       => [
                      'method' => AuthLDAP::IDENTIFIER_LOGIN,
                      'value'  => $login
                   ],
                   'condition'         => $ldap_method['condition'],
                   'user_dn'           => $this->user_dn
                ]);
            } catch (\Throwable $e) {
                Toolbox::logError($e->getMessage());
                $this->addToError(__('Unable to connect to the LDAP directory'));
                return false;
            }

            $dn = $infos['dn'];
            $this->user_found = $dn != '';
            if ($this->user_found && @ldap_bind($this->ldap_connection, $dn, $password)) {
                //Hook to implement to restrict access by checking the ldap directory
                if (Plugin::doHookFunction("restrict_ldap_auth", $infos)) {
                    return $infos;
                }
                $this->addToError(__('User not authorized to connect in ITSM-NG'));
                //Use is present by has no right to connect because of a plugin
                return false;
            } else {
                // Incorrect login
                $this->addToError(__('Incorrect username or password'));
                //Use is not present anymore in the directory!
                return false;
            }
        } else {
            $this->addToError(__('Unable to connect to the LDAP directory'));
            //Directory is not available
            return false;
        }
    }

    /**
     * Check is a password match the stored hash
     *
     * @since 0.85
     *
     * @param string $pass Password (pain-text)
     * @param string $hash Hash
     *
     * @return boolean
     */
    public static function checkPassword($pass, $hash)
    {

        $tmp = password_get_info($hash);

        if (isset($tmp['algo']) && $tmp['algo']) {
            $ok = password_verify($pass, $hash);
        } elseif (strlen($hash) == 32) {
            $ok = md5($pass) === $hash;
        } elseif (strlen($hash) == 40) {
            $ok = sha1($pass) === $hash;
        } else {
            $salt = substr($hash, 0, 8);
            $ok = ($salt . sha1($salt . $pass) === $hash);
        }

        return $ok;
    }

    /**
     * Is the hash stored need to be regenerated
     *
     * @since 0.85
     *
     * @param string $hash Hash
     *
     * @return boolean
     */
    public static function needRehash($hash)
    {

        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    /**
     * Compute the hash for a password
     *
     * @since 0.85
     *
     * @param string $pass Password
     *
     * @return string
     */
    public static function getPasswordHash($pass)
    {

        return password_hash($pass, PASSWORD_DEFAULT);
    }

    /**
     * Find a user in the GLPI DB
     *
     * try to connect to DB
     * update the instance variable user with the user who has the name $name
     * and the password is $password in the DB.
     * If not found or can't connect to DB updates the instance variable err
     * with an eventual error message
     *
     * @global DBmysql $DB
     * @param string $name     User Login
     * @param string $password User Password
     *
     * @return boolean user in GLPI DB with the right password
     */
    public function connection_db($name, $password)
    {
        global $CFG_GLPI, $DB;

        $pass_expiration_delay = (int)$CFG_GLPI['password_expiration_delay'];
        $lock_delay            = (int)$CFG_GLPI['password_expiration_lock_delay'];

        // SQL query
        $result = $DB->request(
            [
              'SELECT' => [
                 'id',
                 'password',
                 new QueryExpression(
                     sprintf(
                         'ADDDATE(%s, INTERVAL %d DAY) AS ' . $DB->quoteName('password_expiration_date'),
                         $DB->quoteName('password_last_update'),
                         $pass_expiration_delay
                     )
                 ),
                 new QueryExpression(
                     sprintf(
                         'ADDDATE(%s, INTERVAL %d DAY) AS ' . $DB->quoteName('lock_date'),
                         $DB->quoteName('password_last_update'),
                         $pass_expiration_delay + $lock_delay
                     )
                 )
              ],
              'FROM'   => User::getTable(),
              'WHERE'  =>  [
                 'name'     => $name,
                 'authtype' => self::DB_GLPI,
                 'auths_id' => 0,
              ]
            ]
        );

        // Have we a result ?
        if ($result->numrows() == 1) {
            $row = $result->next();
            $password_db = $row['password'];

            if (self::checkPassword($password, $password_db)) {
                // Disable account if password expired
                if (
                    -1 !== $pass_expiration_delay && -1 !== $lock_delay
                    && $row['lock_date'] < $_SESSION['glpi_currenttime']
                ) {
                    $user = new User();
                    $user->update(
                        [
                          'id'        => $row['id'],
                          'is_active' => 0,
                        ]
                    );
                }
                if (
                    -1 !== $pass_expiration_delay
                    && $row['password_expiration_date'] < $_SESSION['glpi_currenttime']
                ) {
                    $this->password_expired = 1;
                }

                // Update password if needed
                if (self::needRehash($password_db)) {
                    $input = [
                       'id' => $row['id'],
                    ];
                    // Set glpiID to allow password update
                    $_SESSION['glpiID'] = $input['id'];
                    $input['password'] = $password;
                    $input['password2'] = $password;
                    $user = new User();
                    $user->update($input);
                }
                $this->user->getFromDBByCrit(['id' => $row['id']]);
                $this->extauth                  = 0;
                $this->user_present             = 1;
                $this->user->fields["authtype"] = self::DB_GLPI;
                $this->user->fields["password"] = $password;

                // apply rule rights on local user
                $rules  = new RuleRightCollection();
                $groups = Group_User::getUserGroups($row['id']);
                $groups_id = array_column($groups, 'id');
                $result = $rules->processAllRules(
                    $groups_id,
                    Toolbox::stripslashes_deep($this->user->fields),
                    [
                      'type'  => Auth::DB_GLPI,
                      'login' => $this->user->fields['name'],
                      'email' => UserEmail::getDefaultForUser($row['id'])
                    ]
                );

                $this->user->fields = $result + [
                   '_ruleright_process' => true,
                ];

                return true;
            }
        }
        $this->addToError(__('Incorrect username or password'));
        return false;
    }

    /**
     * Try to get login of external auth method
     *
     * @param integer $authtype external auth type (default 0)
     *
     * @return boolean user login success
     */
    public function getAlternateAuthSystemsUserLogin($authtype = 0)
    {
        global $CFG_GLPI;

        switch ($authtype) {
            case self::CAS:
                if (!Toolbox::canUseCAS()) {
                    Toolbox::logError("CAS lib not installed");
                    return false;
                }

                if (phpCAS::getVersion() >= "1.5.0") {
                    if ($_SERVER['SERVER_PORT'] == "443") {
                        $VD_service_base_url = "https://" . $_SERVER['SERVER_NAME'];
                    } else {
                        $VD_service_base_url = "http://" . $_SERVER['SERVER_NAME'];
                    }
                    phpCAS::client(
                        constant($CFG_GLPI["cas_version"]),
                        $CFG_GLPI["cas_host"],
                        intval($CFG_GLPI["cas_port"]),
                        $CFG_GLPI["cas_uri"],
                        $VD_service_base_url,
                        false
                    );
                } else {
                    $url_base = parse_url((string) $CFG_GLPI["url_base"]);
                    $service_base_url = $url_base["scheme"] . "://" .
                        $url_base["host"] . (isset($url_base["port"]) ? ":" .
                        $url_base["port"] : "");
                    phpCAS::client(
                        constant($CFG_GLPI["cas_version"]),
                        $CFG_GLPI["cas_host"],
                        intval($CFG_GLPI["cas_port"]),
                        $CFG_GLPI["cas_uri"],
                        $service_base_url,
                        false
                    );
                }

                // no SSL validation for the CAS server
                phpCAS::setNoCasServerValidation();

                // force CAS authentication
                phpCAS::forceAuthentication();
                $this->user->fields['name'] = phpCAS::getUser();

                // extract e-mail information
                if (phpCAS::hasAttribute("mail")) {
                    $this->user->fields['_useremails'] = [phpCAS::getAttribute("mail")];
                }

                return true;

            case self::EXTERNAL:
                $ssovariable = Dropdown::getDropdownName(
                    'glpi_ssovariables',
                    $CFG_GLPI["ssovariables_id"]
                );
                $login_string = '';
                // MoYo : checking REQUEST create a security hole for me !
                if (isset($_SERVER[$ssovariable])) {
                    $login_string = $_SERVER[$ssovariable];
                }
                // else {
                //    $login_string = $_REQUEST[$ssovariable];
                // }
                $login        = $login_string;
                $pos          = stripos((string) $login_string, "\\");
                if (!$pos === false) {
                    $login = substr((string) $login_string, $pos + 1);
                }
                if ($CFG_GLPI['existing_auth_server_field_clean_domain']) {
                    $pos = stripos((string) $login, "@");
                    if (!$pos === false) {
                        $login = substr((string) $login, 0, $pos);
                    }
                }
                if (self::isValidLogin($login)) {
                    $this->user->fields['name'] = $login;
                    // Get data from SSO if defined
                    $ret = $this->user->getFromSSO();
                    if (!$ret) {
                        return false;
                    }
                    $_SESSION['glpi_remote_user'] = $login_string;
                    return true;
                }
                break;

            case self::X509:
                // From eGroupWare  http://www.egroupware.org
                // an X.509 subject looks like:
                // CN=john.doe/OU=Department/O=Company/C=xx/Email=john@comapy.tld/L=City/
                $sslattribs = explode('/', (string) $_SERVER['SSL_CLIENT_S_DN']);
                $sslattributes = [];
                while ($sslattrib = next($sslattribs)) {
                    list($key, $val)      = explode('=', $sslattrib);
                    $sslattributes[$key] = $val;
                }
                if (
                    isset($sslattributes[$CFG_GLPI["x509_email_field"]])
                    && NotificationMailing::isUserAddressValid($sslattributes[$CFG_GLPI["x509_email_field"]])
                    && self::isValidLogin($sslattributes[$CFG_GLPI["x509_email_field"]])
                ) {
                    $restrict = false;
                    $CFG_GLPI["x509_ou_restrict"] = trim((string) $CFG_GLPI["x509_ou_restrict"]);
                    if (!empty($CFG_GLPI["x509_ou_restrict"])) {
                        $split = explode('$', $CFG_GLPI["x509_ou_restrict"]);

                        if (!in_array($sslattributes['OU'], $split)) {
                            $restrict = true;
                        }
                    }
                    $CFG_GLPI["x509_o_restrict"] = trim((string) $CFG_GLPI["x509_o_restrict"]);
                    if (!empty($CFG_GLPI["x509_o_restrict"])) {
                        $split = explode('$', $CFG_GLPI["x509_o_restrict"]);

                        if (!in_array($sslattributes['O'], $split)) {
                            $restrict = true;
                        }
                    }
                    $CFG_GLPI["x509_cn_restrict"] = trim((string) $CFG_GLPI["x509_cn_restrict"]);
                    if (!empty($CFG_GLPI["x509_cn_restrict"])) {
                        $split = explode('$', $CFG_GLPI["x509_cn_restrict"]);

                        if (!in_array($sslattributes['CN'], $split)) {
                            $restrict = true;
                        }
                    }

                    if (!$restrict) {
                        $this->user->fields['name'] = $sslattributes[$CFG_GLPI["x509_email_field"]];

                        // Can do other things if need : only add it here
                        $this->user->fields['email'] = $this->user->fields['name'];
                        return true;
                    }
                }
                break;

            case self::API:
                if ($CFG_GLPI['enable_api_login_external_token']) {
                    $user = new User();
                    if ($user->getFromDBbyToken($_REQUEST['user_token'], 'api_token')) {
                        $this->user = $user;
                        return true;
                    }
                } else {
                    $this->addToError(__("Login with external token disabled"));
                }
                break;
            case self::COOKIE:
                $cookie_name   = session_name() . '_rememberme';

                if ($CFG_GLPI["login_remember_time"]) {
                    $data = json_decode((string) $_COOKIE[$cookie_name], true);
                    if (count($data) === 2) {
                        list($cookie_id, $cookie_token) = $data;

                        $user = new User();
                        $user->getFromDB($cookie_id);
                        $hash = $user->getAuthToken('cookie_token');

                        if (Auth::checkPassword($cookie_token, $hash)) {
                            $this->user->fields['name'] = $user->fields['name'];
                            return true;
                        } else {
                            $this->addToError(__("Invalid cookie data"));
                        }
                    }
                } else {
                    $this->addToError(__("Auto login disabled"));
                }

                //Remove cookie to allow new login
                Auth::setRememberMeCookie('');
                break;
        }
        return false;
    }

    /**
     * Get the current identification error
     *
     * @return string current identification error
     */
    public function getErr()
    {
        return implode("<br>\n", $this->getErrors());
    }

    /**
     * Get errors
     *
     * @since 9.4
     *
     * @return array
     */
    public function getErrors()
    {
        return $this->errors;
    }

    /**
     * Get the current user object
     *
     * @return object current user
     */
    public function getUser()
    {
        return $this->user;
    }

    /**
     * Get all the authentication methods parameters
     * and return it as an array
     *
     * @return void
     */
    public function getAuthMethods()
    {

        //Return all the authentication methods in an array
        $this->authtypes = [
           'ldap' => getAllDataFromTable('glpi_authldaps'),
           'mail' => getAllDataFromTable('glpi_authmails')
        ];
    }

    /**
     * Add a message to the global identification error message
     *
     * @param string $message the message to add
     *
     * @return void
     */
    public function addToError($message)
    {
        if (!in_array($message, $this->errors)) {
            $this->errors[] = $message;
        }
    }

    /**
     * Manage use authentication and initialize the session
     *
     * @param string  $login_name      Login
     * @param string  $login_password  Password
     * @param boolean $noauto          (false by default)
     * @param bool    $remember_me
     * @param string  $login_auth      Type of auth - id of the auth
     *
     * @return boolean (success)
     */
    public function login($login_name, $login_password, $noauto = false, $remember_me = false, $login_auth = '')
    {
        global $DB, $CFG_GLPI;

        $this->getAuthMethods();
        $this->user_present  = 1;
        $this->auth_succeded = false;
        //In case the user was deleted in the LDAP directory
        $user_deleted_ldap   = false;

        // Trim login_name : avoid LDAP search errors
        $login_name = trim($login_name);

        // manage the $login_auth (force the auth source of the user account)
        $this->user->fields["auths_id"] = 0;
        if ($login_auth == 'local') {
            $authtype = self::DB_GLPI;
            $this->user->fields["authtype"] = self::DB_GLPI;
        } elseif (preg_match('/^(?<type>ldap|mail|external)-(?<id>\d+)$/', $login_auth, $auth_matches)) {
            $this->user->fields["auths_id"] = (int)$auth_matches['id'];
            if ($auth_matches['type'] == 'ldap') {
                $authtype = self::LDAP;
            } elseif ($auth_matches['type'] == 'mail') {
                $authtype = self::MAIL;
            } elseif ($auth_matches['type'] == 'external') {
                $authtype = self::EXTERNAL;
            }
            $this->user->fields['authtype'] = $authtype;
        }
        if (!$noauto && ($authtype = self::checkAlternateAuthSystems())) {
            if (
                $this->getAlternateAuthSystemsUserLogin($authtype)
                && !empty($this->user->fields['name'])
            ) {
                // Used for log when login process failed
                $login_name                        = $this->user->fields['name'];
                $this->auth_succeded               = true;
                $this->user_present                = $authtype == self::API
                    || $this->user->getFromDBbyName(addslashes((string) $login_name));
                $this->extauth                     = 1;
                $user_dn                           = false;

                if (array_key_exists('_useremails', $this->user->fields)) {
                    $email = $this->user->fields['_useremails'];
                }

                $ldapservers = [];
                //if LDAP enabled too, get user's infos from LDAP
                if (Toolbox::canUseLdap()) {
                    //User has already authenticate, at least once : it's ldap server if filled
                    if (
                        isset($this->user->fields["auths_id"])
                        && ($this->user->fields["auths_id"] > 0)
                    ) {
                        $authldap = new AuthLDAP();
                        //If ldap server is enabled
                        if (
                            $authldap->getFromDB($this->user->fields["auths_id"])
                            && $authldap->fields['is_active']
                        ) {
                            $ldapservers[] = $authldap->fields;
                        }
                    } else { // User has never been authenticated : try all active ldap server to find the right one
                        foreach (getAllDataFromTable('glpi_authldaps', ['is_active' => 1]) as $ldap_config) {
                            $ldapservers[] = $ldap_config;
                        }
                    }

                    $ldapservers_status = false;
                    foreach ($ldapservers as $ldap_method) {
                        $ds = AuthLDAP::connectToServer(
                            $ldap_method["host"],
                            $ldap_method["port"],
                            $ldap_method["rootdn"],
                            Toolbox::sodiumDecrypt($ldap_method["rootdn_passwd"]),
                            $ldap_method["use_tls"],
                            $ldap_method["deref_option"]
                        );

                        if ($ds) {
                            $ldapservers_status = true;
                            $params = [
                               'method' => AuthLDAP::IDENTIFIER_LOGIN,
                               'fields' => [
                                  AuthLDAP::IDENTIFIER_LOGIN => $ldap_method["login_field"],
                               ],
                            ];
                            try {
                                $user_dn = AuthLDAP::searchUserDn($ds, [
                                   'basedn'            => $ldap_method["basedn"],
                                   'login_field'       => $ldap_method['login_field'],
                                   'search_parameters' => $params,
                                   'condition'         => $ldap_method["condition"],
                                   'user_params'       => [
                                      'method' => AuthLDAP::IDENTIFIER_LOGIN,
                                      'value'  => $login_name
                                   ],
                                ]);
                            } catch (\RuntimeException $e) {
                                Toolbox::logError($e->getMessage());
                                $user_dn = false;
                            }
                            if ($user_dn) {
                                $this->user_found = true;
                                $this->user->fields['auths_id'] = $ldap_method['id'];
                                $this->user->getFromLDAP(
                                    $ds,
                                    $ldap_method,
                                    $user_dn['dn'],
                                    $login_name,
                                    !$this->user_present
                                );
                                break;
                            }
                        }
                    }
                }
                if (
                    (count($ldapservers) == 0)
                    && ($authtype == self::EXTERNAL)
                ) {
                    // Case of using external auth and no LDAP servers, so get data from external auth
                    $this->user->getFromSSO();
                } else {
                    if ($this->user->fields['authtype'] == self::LDAP) {
                        if (!$ldapservers_status) {
                            $this->auth_succeded = false;
                            $this->addToError(_n(
                                'Connection to LDAP directory failed',
                                'Connection to LDAP directories failed',
                                count($ldapservers)
                            ));
                        } elseif (!$user_dn && $this->user_present) {
                            //If user is set as present in GLPI but no LDAP DN found : it means that the user
                            //is not present in an ldap directory anymore
                            $user_deleted_ldap = true;
                            $this->addToError(_n(
                                'User not found in LDAP directory',
                                'User not found in LDAP directories',
                                count($ldapservers)
                            ));
                        }
                    }
                }
                // Reset to secure it
                $this->user->fields['name']       = $login_name;
                $this->user->fields["last_login"] = $_SESSION["glpi_currenttime"];
            } else {
                $this->addToError(__('Empty login or password'));
            }
        }

        if (!$this->auth_succeded) {
            if (
                empty($login_name) || strstr((string) $login_name, "\0")
                || empty($login_password) || strstr($login_password, "\0")
            ) {
                $this->addToError(__('Empty login or password'));
            } else {
                // Try connect local user if not yet authenticated
                if (
                    empty($login_auth)
                    || $this->user->fields["authtype"] == $this::DB_GLPI
                ) {
                    $this->auth_succeded = $this->connection_db(
                        addslashes((string) $login_name),
                        $login_password
                    );
                }

                // Try to connect LDAP user if not yet authenticated
                if (!$this->auth_succeded) {
                    if (
                        empty($login_auth)
                        || $this->user->fields["authtype"] == $this::CAS
                        || $this->user->fields["authtype"] == $this::EXTERNAL
                        || $this->user->fields["authtype"] == $this::LDAP
                    ) {
                        if (Toolbox::canUseLdap()) {
                            AuthLDAP::tryLdapAuth(
                                $this,
                                $login_name,
                                $login_password,
                                $this->user->fields["auths_id"]
                            );
                            if ($this->ldap_connection !== false && (!$this->auth_succeded && !$this->user_found)) {
                                $search_params = [
                                   'name'     => addslashes((string) $login_name),
                                   'authtype' => $this::LDAP
                                ];
                                if (!empty($login_auth)) {
                                    $search_params['auths_id'] = $this->user->fields["auths_id"];
                                }
                                if ($this->user->getFromDBByCrit($search_params)) {
                                    $user_deleted_ldap = true;
                                };
                            }
                        }
                    }
                }

                // Try connect MAIL server if not yet authenticated
                if (!$this->auth_succeded) {
                    if (
                        empty($login_auth)
                        || $this->user->fields["authtype"] == $this::MAIL
                    ) {
                        AuthMail::tryMailAuth(
                            $this,
                            $login_name,
                            $login_password,
                            $this->user->fields["auths_id"]
                        );
                    }
                }
            }
        }

        if ($user_deleted_ldap) {
            User::manageDeletedUserInLdap($this->user->fields["id"]);
            $this->auth_succeded = false;
        }
        // Ok, we have gathered sufficient data, if the first return false the user
        // is not present on the DB, so we add him.
        // if not, we update him.
        if ($this->auth_succeded) {
            //Set user an not deleted from LDAP
            $this->user->fields['is_deleted_ldap'] = 0;

            // Prepare data
            $this->user->fields["last_login"] = $_SESSION["glpi_currenttime"];
            if ($this->extauth) {
                $this->user->fields["_extauth"] = 1;
            }

            if ($DB->isSlave()) {
                if (!$this->user_present) { // Can't add in slave mode
                    $this->addToError(__('User not authorized to connect in ITSM-NG'));
                    $this->auth_succeded = false;
                }
            } else {
                if ($this->user_present) {
                    // First stripslashes to avoid double slashes
                    $input = Toolbox::stripslashes_deep($this->user->fields);
                    // Then ensure addslashes
                    $input = Toolbox::addslashes_deep($input);

                    // Planning preferences are saved separately as JSON.
                    unset($input['plannings']);

                    // Add the user e-mail if present
                    if (isset($email)) {
                        $this->user->fields['_useremails'] = $email;
                    }
                    // Apply rule-generated rights before validating default preferences.
                    $defaults = [];
                    if (isset($input['_ruleright_process'])) {
                        foreach (['entities_id', 'profiles_id'] as $field) {
                            if (isset($input[$field])) {
                                $defaults[$field] = $input[$field];
                                unset($input[$field]);
                            }
                        }
                    }

                    if ($this->user->update($input) && count($defaults)) {
                        $this->user->update(['id' => $input['id']] + $defaults);
                    }
                } elseif ($CFG_GLPI["is_users_auto_add"]) {
                    // Auto add user
                    // First stripslashes to avoid double slashes
                    $input = Toolbox::stripslashes_deep($this->user->fields);
                    // Then ensure addslashes
                    $input = Toolbox::addslashes_deep($input);
                    unset($this->user->fields);
                    if ($authtype == self::EXTERNAL && !isset($input["authtype"])) {
                        $input["authtype"] = $authtype;
                    }
                    $this->user->add($input);
                } else {
                    // Auto add not enable so auth failed
                    $this->addToError(__('User not authorized to connect in ITSM-NG'));
                    $this->auth_succeded = false;
                }
            }
        }

        // Log Event (if possible)
        if (!$DB->isSlave()) {
            // GET THE IP OF THE CLIENT
            $ip = getenv("HTTP_X_FORWARDED_FOR") ?
               Toolbox::clean_cross_side_scripting_deep(getenv("HTTP_X_FORWARDED_FOR")) :
               getenv("REMOTE_ADDR");

            if ($this->auth_succeded) {
                if (GLPI_DEMO_MODE) {
                    // not translation in GLPI_DEMO_MODE
                    Event::log(0, "system", 3, "login", $login_name . " log in from " . $ip);
                } else {
                    //TRANS: %1$s is the login of the user and %2$s its IP address
                    Event::log(0, "system", 3, "login", sprintf(
                        __('%1$s log in from IP %2$s'),
                        $login_name,
                        $ip
                    ));
                }
            } else {
                if (GLPI_DEMO_MODE) {
                    Event::log(
                        0,
                        "system",
                        3,
                        "login",
                        "login",
                        "Connection failed for " . $login_name . " ($ip)"
                    );
                } else {
                    //TRANS: %1$s is the login of the user and %2$s its IP address
                    Event::log(0, "system", 3, "login", sprintf(
                        __('Failed login for %1$s from IP %2$s'),
                        $login_name,
                        $ip
                    ));
                }
            }
        }

        Session::init($this);

        if ($noauto) {
            $_SESSION["noAUTO"] = 1;
        }

        if ($this->auth_succeded && $CFG_GLPI['login_remember_time'] > 0 && $remember_me) {
            $token = $this->user->getAuthToken('cookie_token', true);

            if ($token) {
                $data = json_encode([
                   $this->user->fields['id'],
                   $token,
                ]);

                //Send cookie to browser
                Auth::setRememberMeCookie($data);
            }
        }

        if ($this->auth_succeded && !empty($this->user->fields['timezone']) && 'null' !== strtolower((string) $this->user->fields['timezone'])) {
            //set user timezone, if any
            $_SESSION['glpi_tz'] = $this->user->fields['timezone'];
            $DB->setTimezone($this->user->fields['timezone']);
        }

        return $this->auth_succeded;
    }

    /**
     * Print all the authentication methods
     *
     * @param array $options Possible options:
     * - name : Name of the select (default is auths_id)
     * - value : Selected value (default 0)
     * - display : If true, the dropdown is displayed instead of returned (default true)
     * - display_emptychoice : If true, an empty option is added (default true)
     *
     * @return void|string (Based on 'display' option)
     */
    public static function dropdown($options = [])
    {
        global $DB;

        $p = [
           'name'                => 'auths_id',
           'value'               => 0,
           'display'             => true,
           'display_emptychoice' => true,
        ];

        if (is_array($options) && count($options)) {
            foreach ($options as $key => $val) {
                $p[$key] = $val;
            }
        }

        $methods = [
           self::DB_GLPI => __('Authentication on ITSM-NG database'),
        ];

        $result = $DB->request([
           'FROM'   => 'glpi_authldaps',
           'COUNT'  => 'cpt',
           'WHERE'  => [
              'is_active' => 1
           ]
        ])->next();

        if ($result['cpt'] > 0) {
            $methods[self::LDAP]     = __('Authentication on a LDAP directory');
            $methods[self::EXTERNAL] = __('External authentications');
        }

        $result = $DB->request([
           'FROM'   => 'glpi_authmails',
           'COUNT'  => 'cpt',
           'WHERE'  => [
              'is_active' => 1
           ]
        ])->next();

        if ($result['cpt'] > 0) {
            $methods[self::MAIL] = __('Authentication on mail server');
        }

        return Dropdown::showFromArray($p['name'], $methods, $p);
    }

    /**
     * Builds CAS versions dropdown
     * @param string $value (default 'CAS_VERSION_2_0')
     *
     * @return string
     */
    public static function dropdownCasVersion($value = 'CAS_VERSION_2_0')
    {
        $options['CAS_VERSION_1_0'] = __('Version 1');
        $options['CAS_VERSION_2_0'] = __('Version 2');
        $options['CAS_VERSION_3_0'] = __('Version 3+');
        return Dropdown::showFromArray('cas_version', $options, ['value' => $value]);
    }

    /**
     * Get name of an authentication method
     *
     * @param integer $authtype Authentication method
     * @param integer $auths_id Authentication method ID
     * @param integer $link     show links to config page? (default 0)
     * @param string  $name     override the name if not empty (default '')
     *
     * @return string
     */
    public static function getMethodName($authtype, $auths_id, $link = 0, $name = '')
    {

        switch ($authtype) {
            case self::LDAP:
                $auth = new AuthLDAP();
                if ($auth->getFromDB($auths_id)) {
                    //TRANS: %1$s is the auth method type, %2$s the auth method name or link
                    return sprintf(__('%1$s: %2$s'), AuthLDAP::getTypeName(1), $auth->getLink());
                }
                return sprintf(__('%1$s: %2$s'), AuthLDAP::getTypeName(1), $name);

            case self::MAIL:
                $auth = new AuthMail();
                if ($auth->getFromDB($auths_id)) {
                    //TRANS: %1$s is the auth method type, %2$s the auth method name or link
                    return sprintf(__('%1$s: %2$s'), AuthLDAP::getTypeName(1), $auth->getLink());
                }
                return sprintf(__('%1$s: %2$s'), __('Email server'), $name);

            case self::CAS:
                if ($auths_id > 0) {
                    $auth = new AuthLDAP();
                    if ($auth->getFromDB($auths_id)) {
                        return sprintf(
                            __('%1$s: %2$s'),
                            sprintf(
                                __('%1$s + %2$s'),
                                __('CAS'),
                                AuthLDAP::getTypeName(1)
                            ),
                            $auth->getLink()
                        );
                    }
                }
                return __('CAS');

            case self::X509:
                if ($auths_id > 0) {
                    $auth = new AuthLDAP();
                    if ($auth->getFromDB($auths_id)) {
                        return sprintf(
                            __('%1$s: %2$s'),
                            sprintf(
                                __('%1$s + %2$s'),
                                __('x509 certificate authentication'),
                                AuthLDAP::getTypeName(1)
                            ),
                            $auth->getLink()
                        );
                    }
                }
                return __('x509 certificate authentication');

            case self::EXTERNAL:
                if ($auths_id > 0) {
                    $auth = new AuthLDAP();
                    if ($auth->getFromDB($auths_id)) {
                        return sprintf(
                            __('%1$s: %2$s'),
                            sprintf(
                                __('%1$s + %2$s'),
                                __('Other'),
                                AuthLDAP::getTypeName(1)
                            ),
                            $auth->getLink()
                        );
                    }
                }
                return __('Other');

            case self::DB_GLPI:
                return __('ITSM-NG internal database');

            case self::API:
                return __("API");

            case self::NOT_YET_AUTHENTIFIED:
                return __('Not yet authenticated');
        }
        return '';
    }

    /**
     * Get all the authentication methods parameters for a specific authtype
     *  and auths_id and return it as an array
     *
     * @param integer $authtype Authentication method
     * @param integer $auths_id Authentication method ID
     *
     * @return mixed
     */
    public static function getMethodsByID($authtype, $auths_id)
    {

        switch ($authtype) {
            case self::X509:
            case self::EXTERNAL:
            case self::CAS:
            case self::LDAP:
                $auth = new AuthLDAP();
                if ($auths_id > 0 && $auth->getFromDB($auths_id)) {
                    return ($auth->fields);
                }
                break;

            case self::MAIL:
                $auth = new AuthMail();
                if ($auths_id > 0 && $auth->getFromDB($auths_id)) {
                    return ($auth->fields);
                }
                break;
        }
        return [];
    }

    /**
     * Is an external authentication used?
     *
     * @return boolean
     */
    public static function useAuthExt()
    {

        global $CFG_GLPI;

        //Get all the ldap directories
        if (AuthLDAP::useAuthLdap()) {
            return true;
        }

        if (AuthMail::useAuthMail()) {
            return true;
        }

        if (!empty($CFG_GLPI["x509_email_field"])) {
            return true;
        }

        // Existing auth method
        if (!empty($CFG_GLPI["ssovariables_id"])) {
            return true;
        }

        // Using CAS server
        if (!empty($CFG_GLPI["cas_host"])) {
            return true;
        }

        // Using API login with personnal token
        if (!empty($_REQUEST['user_token'])) {
            return true;
        }

        return false;
    }

    /**
     * Is an alternate auth?
     *
     * @param integer $authtype auth type
     *
     * @return boolean
     */
    public static function isAlternateAuth($authtype)
    {
        return in_array($authtype, [self::X509, self::CAS, self::EXTERNAL, self::API, self::COOKIE]);
    }

    /**
     * Check alternate authentication systems
     *
     * @param boolean $redirect        need to redirect (true) or get type of Auth system which match
     *                                (false by default)
     * @param string  $redirect_string redirect string if exists (default '')
     *
     * @return void|integer nothing if redirect is true, else Auth system ID
     */
    public static function checkAlternateAuthSystems($redirect = false, $redirect_string = '')
    {
        global $CFG_GLPI;

        if (isset($_GET["noAUTO"]) || isset($_POST["noAUTO"])) {
            return false;
        }
        $redir_string = "";
        if (!empty($redirect_string)) {
            $redir_string = "?redirect=" . $redirect_string;
        }
        // Using x509 server
        if (
            !empty($CFG_GLPI["x509_email_field"])
            && isset($_SERVER['SSL_CLIENT_S_DN'])
            && strstr((string) $_SERVER['SSL_CLIENT_S_DN'], (string) $CFG_GLPI["x509_email_field"])
        ) {
            if ($redirect) {
                Html::redirect($CFG_GLPI["root_doc"] . "/front/login.php" . $redir_string);
            } else {
                return self::X509;
            }
        }
        // Existing auth method
        //Look for the field in $_SERVER AND $_REQUEST
        // MoYo : checking REQUEST create a security hole for me !
        $ssovariable = Dropdown::getDropdownName('glpi_ssovariables', $CFG_GLPI["ssovariables_id"]);
        if (
            $CFG_GLPI["ssovariables_id"]
            && (
                (isset($_SERVER[$ssovariable]) && !empty($_SERVER[$ssovariable]))
                /*|| (isset($_REQUEST[$ssovariable]) && !empty($_REQUEST[$ssovariable]))*/
            )
        ) {
            if ($redirect) {
                Html::redirect($CFG_GLPI["root_doc"] . "/front/login.php" . $redir_string);
            } else {
                return self::EXTERNAL;
            }
        }

        // using user token for api login
        if (!empty($_REQUEST['user_token'])) {
            return self::API;
        }

        // Using CAS server
        if (!empty($CFG_GLPI["cas_host"])) {
            if ($redirect) {
                Html::redirect($CFG_GLPI["root_doc"] . "/front/login.php" . $redir_string);
            } else {
                return self::CAS;
            }
        }

        $cookie_name = session_name() . '_rememberme';
        if ($CFG_GLPI["login_remember_time"] && isset($_COOKIE[$cookie_name])) {
            if ($redirect) {
                Html::redirect($CFG_GLPI["root_doc"] . "/front/login.php" . $redir_string);
            } else {
                return self::COOKIE;
            }
        }

        return false;
    }

    /**
     * Redirect user to page if authenticated
     *
     * @param string $redirect redirect string if exists, if null, check in $_POST or $_GET
     *
     * @return void|boolean nothing if redirect is true, else false
     */
    public static function redirectIfAuthenticated($redirect = null)
    {
        global $CFG_GLPI;

        if (!Session::getLoginUserID()) {
            return false;
        }

        if (Session::mustChangePassword()) {
            Html::redirect($CFG_GLPI['root_doc'] . '/front/updatepassword.php');
        }

        if (!$redirect) {
            if (isset($_POST['redirect']) && (strlen((string) $_POST['redirect']) > 0)) {
                $redirect = $_POST['redirect'];
            } elseif (isset($_GET['redirect']) && strlen((string) $_GET['redirect']) > 0) {
                $redirect = $_GET['redirect'];
            }
        }

        //Direct redirect
        if ($redirect) {
            Toolbox::manageRedirect($redirect);
        }

        // Redirect to Command Central if not post-only
        if (Session::getCurrentInterface() == "helpdesk") {
            if ($_SESSION['glpiactiveprofile']['create_ticket_on_login']) {
                Html::redirect($CFG_GLPI['root_doc'] . "/front/helpdesk.public.php?create_ticket=1");
            }
            Html::redirect($CFG_GLPI['root_doc'] . "/front/helpdesk.public.php");
        } else {
            if ($_SESSION['glpiactiveprofile']['create_ticket_on_login']) {
                Html::redirect(Ticket::getFormURL());
            }
            Html::redirect($CFG_GLPI['root_doc'] . "/front/central.php");
        }
    }

    /**
     * Display refresh button in the user page
     *
     * @param User $user User object
     *
     * @return void
     */
    public static function showSynchronizationForm(User $user)
    {
        global $DB, $CFG_GLPI;

        if (!Session::haveRight('user', User::UPDATEAUTHENT) || !$user->can($user->getID(), READ)) {
            return;
        }
        if (in_array($user->getField('authtype'), [self::CAS, self::EXTERNAL, self::X509, self::LDAP])) {
            $server = $DB->request([
                'SELECT' => 'name', 'FROM' => 'glpi_authldaps',
                'WHERE' => ['id' => $user->getField('auths_id'), 'is_active' => 1],
            ]);
            if (count($server)) {
                renderTwigForm([
                    'action' => Toolbox::getItemTypeFormURL('User'),
                    'buttons' => [[
                        'type' => 'submit', 'name' => 'force_ldap_resynch', 'value' => __('Force synchronization'),
                        'class' => 'btn btn-primary', 'icon' => 'fas fa-sync',
                    ]],
                    'content' => [[
                        'visible' => false, 'attributes' => ['hidden' => 'hidden'],
                        'inputs' => [['type' => 'hidden', 'name' => 'id', 'value' => $user->getID()]],
                    ]],
                ]);
            }
        }
        $rand = mt_rand();
        $dropdown = self::dropdown(['name' => 'authtype', 'rand' => $rand, 'display' => false]);
        $field_id = 'show_massiveaction_field_' . $rand;
        renderTwigForm([
            'action' => Toolbox::getItemTypeFormURL('User'),
            'buttons' => [[]],
            'content' => [__('Change of the authentication method') => [
                'visible' => true,
                'inputs' => [
                    ['type' => 'hidden', 'name' => 'id', 'value' => $user->getID()],
                    __('Authentication method') => ['content' => $dropdown . '<span id="' . $field_id . '"></span>', 'col_lg' => 12],
                ],
            ]],
        ]);
        Ajax::updateItemOnSelectEvent('dropdown_authtype' . $rand, $field_id,
            $CFG_GLPI['root_doc'] . '/ajax/dropdownMassiveActionAuthMethods.php',
            ['authtype' => '__VALUE__', 'name' => 'change_auth_method']
        );
    }

    /**
     * Check if a login is valid
     *
     * @param string $login login to check
     *
     * @return boolean
     */
    public static function isValidLogin($login)
    {
        return preg_match("/^[[:alnum:]'@.\-_ ]+$/iu", $login ?? '');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {

        if (!$withtemplate) {
            switch ($item->getType()) {
                case 'User':
                    if (Session::haveRight("user", User::UPDATEAUTHENT) && $item->canUpdateItem()) {
                        return __('Synchronization');
                    }
                    break;
            }
        }
        return '';
    }

    /**
     * Show Tab content
     *
     * @since 0.83
     *
     * @param CommonGLPI $item         Item instance
     * @param integer    $tabnum       Unused (default 0)
     * @param integer    $withtemplate Unused (default 0)
     *
     * @return boolean
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {

        if ($item->getType() == 'User') {
            self::showSynchronizationForm($item);
        }
        return true;
    }

    /**
     * Show form for authentication configuration.
     *
     * @return void|boolean False if the form is not shown due to right error. Form is directly printed.
     */
    public static function showOtherAuthList()
    {
        global $CFG_GLPI;

        if (!Config::canUpdate()) {
            return false;
        }
        $form = [
           'action' => $CFG_GLPI['root_doc'] . '/front/auth.others.php',
           'buttons' => [
              [
                 'name' => 'update',
                 'type' => 'submit',
                 'value' => __('Save'),
                 'class' => 'btn btn-secondary'
              ],
           ],
           'content' => [
              __('CAS authentication') => [
                 'visible' => true,
                 'inputs' => [
                    '' => (!empty($CFG_GLPI["cas_host"])) ? [
                       'content' => _x('authentication', 'Enabled'),
                    ] : [],
                    __('CAS Host') => (function_exists('curl_init') && Toolbox::canUseCAS()) ? [
                       'type' => 'text',
                       'name' => 'cas_host',
                       'value' => $CFG_GLPI["cas_host"],
                    ] : [],
                    __('CAS Version') => (function_exists('curl_init') && Toolbox::canUseCAS()) ? [
                       'type' => 'select',
                       'name' => 'cas_version',
                       'value' => $CFG_GLPI["cas_version"] ?? 'CAS_VERSION_2_0',
                       'values' => [
                          'CAS_VERSION_1_0' => __('Version 1'),
                          'CAS_VERSION_2_0' => __('Version 2'),
                          'CAS_VERSION_3_0' => __('Version 3+'),
                       ],
                    ] : [],
                    _n('Port', 'Ports', 1) => (function_exists('curl_init') && Toolbox::canUseCAS()) ? [
                       'type' => 'text',
                       'name' => 'cas_port',
                       'value' => $CFG_GLPI["cas_port"],
                    ] : [],
                    __('Root directory (optional)') => (function_exists('curl_init') && Toolbox::canUseCAS()) ? [
                       'type' => 'text',
                       'name' => 'cas_uri',
                       'value' => $CFG_GLPI["cas_uri"],
                    ] : [],
                    __('Log out fallback URL') => (function_exists('curl_init') && Toolbox::canUseCAS()) ? [
                       'type' => 'text',
                       'name' => 'cas_logout',
                       'value' => $CFG_GLPI["cas_logout"],
                    ] : [],
                    'curl_init ' . __('Status') => (!function_exists('curl_init')) ? [
                       'content' => "<p class='red'>" . __("The CURL extension for your PHP parser isn't installed") . "</p>",
                       'col_lg' => 12,
                       'col_md' => 12,
                    ] : [],
                    __('Can use CAS') => (!Toolbox::canUseCAS()) ? [
                       'content' => "<p class='red'>" . __("The CAS lib isn't available, ITSM-NG doesn't package it anymore for license compatibility issue.") . "</p>",
                       'col_lg' => 12,
                       'col_md' => 12,
                    ] : [],
                 ]
              ],
              __('x509 certificate authentication') => [
                 'visible' => true,
                 'inputs' => [
                    'x509 ' . __('Status') => (!empty($CFG_GLPI["x509_email_field"])) ? [
                       'content' => _x('authentication', 'Enabled'),
                       'col_lg' => 12,
                       'col_md' => 12,
                    ] : [],
                    __('Email attribute for x509 authentication') => [
                       'type' => 'text',
                       'name' => 'x509_email_field',
                       'value' => $CFG_GLPI["x509_email_field"],
                       'col_lg' => 12,
                       'col_md' => 12,
                    ],
                    sprintf(__('Restrict %s field for x509 authentication (separator $)'), 'OU') => [
                       'type' => 'text',
                       'name' => 'x509_ou_restrict',
                       'value' => $CFG_GLPI["x509_ou_restrict"],
                       'col_lg' => 12,
                       'col_md' => 12,
                    ],
                    sprintf(__('Restrict %s field for x509 authentication (separator $)'), 'CN') => [
                       'type' => 'text',
                       'name' => 'x509_cn_restrict',
                       'value' => $CFG_GLPI["x509_cn_restrict"],
                       'col_lg' => 12,
                       'col_md' => 12,
                    ],
                    sprintf(__('Restrict %s field for x509 authentication (separator $)'), 'O') => [
                       'type' => 'text',
                       'name' => 'x509_o_restrict',
                       'value' => $CFG_GLPI["x509_o_restrict"],
                       'col_lg' => 12,
                       'col_md' => 12,
                    ],
                 ]
                 ],
                 __('Other authentication sent in the HTTP request') => [
                    'visible' => true,
                    'inputs' => [
                       __("Status") => (!empty($CFG_GLPI["ssovariables_id"])) ? [
                          'content' => _x('authentication', 'Enabled'),
                          'col_lg' => 12,
                          'col_md' => 12,
                       ] : [],
                       SsoVariable::getTypeName(1) => [
                          'type' => 'select',
                          'name' => 'ssovariables_id',
                          'value' => $CFG_GLPI["ssovariables_id"],
                          ...getAjaxDropdownOptions('SsoVariable'),
                          'actions' => getItemActionButtons(['info', 'add'], 'SsoVariable'),
                          'col_lg' => 6,
                       ],
                       __('SSO logout url') => [
                          'type' => 'text',
                          'name' => 'ssologout_url',
                          'value' => $CFG_GLPI["ssologout_url"],
                          'col_lg' => 6,
                       ],
                       __('Remove the domain of logins like login@domain') => [
                          'type' => 'checkbox',
                          'name' => 'existing_auth_server_field_clean_domain',
                          'value' => $CFG_GLPI['existing_auth_server_field_clean_domain'],
                          'col_lg' => 6,
                       ],
                       __('Surname') => [
                          'type' => 'text',
                          'name' => 'realname_ssofield',
                          'value' => $CFG_GLPI['realname_ssofield'],
                          'col_lg' => 6,
                       ],
                       __('First name') => [
                          'type' => 'text',
                          'name' => 'firstname_ssofield',
                          'value' => $CFG_GLPI['firstname_ssofield'],
                          'col_lg' => 6,
                       ],
                       __('Comments') => [
                          'type' => 'text',
                          'name' => 'comment_ssofield',
                          'value' => $CFG_GLPI['comment_ssofield'],
                          'col_lg' => 6,
                       ],
                       __('Administrative number') => [
                          'type' => 'text',
                          'name' => 'registration_number_ssofield',
                          'value' => $CFG_GLPI['registration_number_ssofield'],
                       ],
                       _n('Email', 'Emails', 1) => [
                          'type' => 'text',
                          'name' => 'email1_ssofield',
                          'value' => $CFG_GLPI['email1_ssofield'],
                       ],
                       sprintf(__('%1$s %2$s'), _n('Email', 'Emails', 1), '2') => [
                          'type' => 'text',
                          'name' => 'email2_ssofield',
                          'value' => $CFG_GLPI['email2_ssofield'],
                       ],
                       sprintf(__('%1$s %2$s'), _n('Email', 'Emails', 1), '3') => [
                          'type' => 'text',
                          'name' => 'email3_ssofield',
                          'value' => $CFG_GLPI['email3_ssofield'],
                       ],
                       sprintf(__('%1$s %2$s'), _n('Email', 'Emails', 1), '4') => [
                          'type' => 'text',
                          'name' => 'email4_ssofield',
                          'value' => $CFG_GLPI['email4_ssofield'],
                       ],
                       __('Phone') => [
                          'type' => 'text',
                          'name' => 'phone_ssofield',
                          'value' => $CFG_GLPI['phone_ssofield'],
                       ],
                       __('Phone 2') => [
                          'type' => 'text',
                          'name' => 'phone2_ssofield',
                          'value' => $CFG_GLPI['phone2_ssofield'],
                       ],
                       __('Mobile phone') => [
                          'type' => 'text',
                          'name' => 'mobile_ssofield',
                          'value' => $CFG_GLPI['mobile_ssofield'],
                       ],
                       _x('person', 'Title') => [
                          'type' => 'text',
                          'name' => 'title_ssofield',
                          'value' => $CFG_GLPI['title_ssofield'],
                       ],
                       __('Category') => [
                          'type' => 'text',
                          'name' => 'category_ssofield',
                          'value' => $CFG_GLPI['category_ssofield'],
                       ],
                       __('Language') => [
                          'type' => 'text',
                          'name' => 'language_ssofield',
                          'value' => $CFG_GLPI['language_ssofield'],
                       ],
                    ]
                 ]
           ],
        ];
        renderTwigForm($form);
    }

    public static function showAuthOIDCHeader(): void
    {
        // Sessions started before the OIDC rework can still have the old menu.
        $links = $_SESSION['glpimenu']['config']['content']['auth']['options']['oidc']['links'] ?? [];
        if (empty($links['add']) || isset($links['search'])) {
            unset($_SESSION['glpimenu']);
        }
        Html::header(OidcProvider::getTypeName(), $_SERVER['PHP_SELF'], 'config', 'auth', 'oidc');
    }

    /**
     * Show the configured OpenID Connect sources.
     */
    public static function showAuthOIDCConfig()
    {
        global $CFG_GLPI;
        $rows = [];
        $choices = [0 => __('No automatic login')];
        foreach (OidcProvider::all() as $source) {
            $rows[$source['id']] = [
                '<a href="auth.oidc.form.php?id=' . (int) $source['id'] . '">' . OidcProvider::escape($source['name']) . '</a>',
                $source['is_active'] ? __('Yes') : __('No'),
                OidcProvider::escape($source['issuer']),
            ];
            if ($source['is_active']) {
                $choices[$source['id']] = OidcProvider::escape($source['name']);
            }
        }
        renderTwigTemplate('table.twig', [
            'id' => 'oidcSources', 'state_key' => 'OidcProvider',
            'fields' => [__('Name'), __('Active'), __('Issuer URL')], 'values' => $rows,
        ]);
        renderTwigForm([
            'action' => $CFG_GLPI['root_doc'] . '/front/auth.oidc.php',
            'buttons' => [['name' => 'automatic', 'value' => __('Save'), 'class' => 'btn btn-primary']],
            'content' => [__('Automatic login') => ['visible' => true, 'inputs' => [
                __('Automatic login source') => ['type' => 'select', 'name' => 'automatic_provider',
                    'values' => $choices, 'value' => $CFG_GLPI['oidc_auto_login_provider'] ?? 0],
            ]]],
        ]);
    }

    public static function showAuthOIDCForm($id)
    {
        global $CFG_GLPI;
        $source = $id ? OidcProvider::load($id, false) : [];
        $discoveredIssuer = OidcProvider::pendingIssuer($source);
        if ($discoveredIssuer !== null) {
            echo '<p>' . OidcProvider::escape(__('Discovered issuer URL')) . ' <code>'
                . OidcProvider::escape($discoveredIssuer) . '</code></p>';
        }
        $source += ['scope' => 'openid profile email', 'login_claim' => '/preferred_username',
            'email_claim' => '/email', 'use_pkce' => 1, 'link_method' => 'none'];
        $source['button_icon'] = OidcProvider::buttonIconClass($source['button_icon'] ?? '');
        $plugins = array_map([OidcProvider::class, 'escape'], OidcProvider::pluginChoices($source['required_plugin'] ?? ''));
        $field = static function ($name, $type = 'text') use ($source) {
            return ['type' => $type, 'name' => $name, 'value' => $source[$name] ?? '', 'col_lg' => 6];
        };
        $select = static function ($name, array $values) use ($field) {
            return $field($name, 'select') + ['values' => $values];
        };
        $methods = ['none' => __('Disabled'), 'username' => __('Username'), 'email' => __('Email'), 'plugin' => __('Plugin')];
        if (!empty($source['is_legacy'])) {
            $methods['legacy'] = __('Migrated legacy policy');
        }
        renderTwigForm([
            'action' => $CFG_GLPI['root_doc'] . '/front/auth.oidc.form.php',
            'buttons' => [
                ['name' => 'save', 'value' => __('Save'), 'class' => 'btn btn-primary'],
                $id ? ['name' => 'check_issuer', 'value' => __('Check saved issuer'), 'class' => 'btn btn-secondary',
                    'formnovalidate' => 'formnovalidate'] : [],
                $discoveredIssuer !== null ? ['name' => 'apply_discovered_issuer', 'value' => __('Use discovered issuer'),
                    'class' => 'btn btn-secondary', 'formnovalidate' => 'formnovalidate'] : [],
                $id ? ['type' => 'button', 'value' => __('Mapping'), 'class' => 'btn btn-secondary',
                    'onclick' => "window.location.href='auth.oidc_profile.php?id=" . (int) $id . "'"] : [],
            ],
            'content' => [
                __('Connection') => ['visible' => true, 'inputs' => [
                    __('Active') => $field('is_active', 'checkbox'),
                    __('Name') => $field('name') + ['required' => true],
                    __('Issuer URL') => $field('issuer', 'url') + ['required' => true],
                    __('Client ID') => $field('client_id') + ['required' => true],
                    __('Client secret') => ['type' => 'password', 'name' => 'client_secret', 'value' => '', 'autocomplete' => 'new-password', 'col_lg' => 6],
                    __('Scopes') => $field('scope'),
                ]],
                __('Login button') => ['visible' => true, 'inputs' => [
                    __('Login button text') => $field('button_label') + ['maxlength' => 255, 'placeholder' => $source['name'] ?? __('OpenID Connect')],
                    __('Login button icon') => $select('button_icon', array_map([OidcProvider::class, 'escape'], OidcProvider::buttonIcons()))
                        + ['id' => 'oidc-button-icon', 'noLib' => true],
                    __('Use a custom color') => ['type' => 'checkbox', 'name' => 'use_button_color', 'value' => empty($source['button_color']) ? 0 : 1, 'col_lg' => 6],
                    __('Login button color') => ['type' => 'color', 'name' => 'button_color', 'value' => ($source['button_color'] ?? '') ?: '#007bff',
                        'col_lg' => 6],
                ]],
                __('Initial account linking') => ['visible' => true, 'inputs' => [
                    __('Initial account linking') => $select('link_method', $methods) + ['id' => 'oidc-link-method'],
                    __('Allow user creation') => $field('allow_provisioning', 'checkbox'),
                    __('Username claim path') => $field('login_claim'),
                    __('Username claim payload') => $select('login_claim_source', ['userinfo' => 'UserInfo', 'id_token' => __('ID token')]),
                    __('Email claim path') => $field('email_claim'),
                    __('Email claim payload') => $select('email_claim_source', ['userinfo' => 'UserInfo', 'id_token' => __('ID token')]),
                    __('Allow email linking without a verification claim') => $field('allow_missing_email_verified', 'checkbox')
                        + ['id' => 'oidc-allow-missing-email-verified'],
                ]],
                __('Advanced settings') => ['visible' => true, 'inputs' => [
                    __('Required plugin') => $select('required_plugin', $plugins),
                    __('Proxy') => $field('proxy'),
                    __('Certificate path') => $field('cert'),
                    __('Logout return URL') => $field('logout_redirect', 'url'),
                    __('Use PKCE (S256)') => $field('use_pkce', 'checkbox'),
                ]],
            ],
        ], '', $source);
        echo <<<'HTML'
<script>
    $(function() {
        const linkMethod = $('#oidc-link-method');
        const verificationField = $('#oidc-allow-missing-email-verified').closest('.col-12');
        const updateVisibility = function() {
            verificationField.prop('hidden', linkMethod.val() !== 'email');
        };
        linkMethod.on('change', updateVisibility);
        updateVisibility();

        const formatIcon = function(option) {
            if (!option.id) {
                return option.text;
            }
            return $('<span>').append($('<i>', {class: option.id, 'aria-hidden': 'true'}))
                .append(document.createTextNode(' ' + option.text));
        };
        $('#oidc-button-icon').select2({
            theme: 'bootstrap-5',
            width: '100%',
            templateResult: formatIcon,
            templateSelection: formatIcon
        });
    });
</script>
HTML;
    }


    /**
     * Get authentication methods available
     *
     * @return array
     */
    public static function getLoginAuthMethods()
    {
        global $DB;

        $elements = [
           '_default'  => 'local',
           'local'     => __("ITSM-NG internal database")
        ];

        // Get LDAP
        if (Toolbox::canUseLdap()) {
            $iterator = $DB->request([
               'FROM'   => 'glpi_authldaps',
               'WHERE'  => [
                  'is_active' => 1
               ],
               'ORDER'  => ['name']
            ]);
            while ($data = $iterator->next()) {
                $elements['ldap-' . $data['id']] = $data['name'];
                if ($data['is_default'] == 1) {
                    $elements['_default'] = 'ldap-' . $data['id'];
                }
            }
        }

        // GET Mail servers
        $iterator = $DB->request([
           'FROM'   => 'glpi_authmails',
           'WHERE'  => [
              'is_active' => 1
           ],
           'ORDER'  => ['name']
        ]);
        while ($data = $iterator->next()) {
            $elements['mail-' . $data['id']] = $data['name'];
        }

        return $elements;
    }

    /**
     * Get the authentication methods for login
     */
    public static function dropdownLogin(): array
    {
        $elements = self::getLoginAuthMethods();
        if (count($elements) > 1) {
            unset($elements['_default']);
            return $elements;
        } elseif (count($elements) == 1) {
            return null;
        }
    }

    /**
     * Get the authentication source for login
     */
    public static function getDefaultLoginAuthSource(): string
    {
        $elements = self::getLoginAuthMethods();
        return $elements['_default'];
    }

    public static function getIcon()
    {
        return "fas fa-sign-in-alt";
    }

    /**
     * Defines "rememberme" cookie.
     *
     * @param string $cookie_value
     *
     * @return void
     */
    public static function setRememberMeCookie(string $cookie_value): void
    {
        global $CFG_GLPI;

        $cookie_name     = session_name() . '_rememberme';
        $cookie_lifetime = empty($cookie_value) ? time() - 3600 : time() + $CFG_GLPI['login_remember_time'];
        $cookie_path     = ini_get('session.cookie_path');
        $cookie_domain   = ini_get('session.cookie_domain');
        $cookie_secure   = (bool)ini_get('session.cookie_secure');

        if (empty($cookie_value) && !isset($_COOKIE[$cookie_name])) {
            return;
        }

        setcookie($cookie_name, $cookie_value, $cookie_lifetime, $cookie_path, $cookie_domain, $cookie_secure, true);

        if (empty($cookie_value)) {
            unset($_COOKIE[$cookie_name]);
        } else {
            $_COOKIE[$cookie_name] = $cookie_value;
        }
    }
}
