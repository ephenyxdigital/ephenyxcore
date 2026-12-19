<?php

namespace EphenyxDigital\EphenyxCore;


/**
 * Class CountryCore
 *
 * @since 2.1.0.0
 */
class Country extends PhenyxObjectModel {

	public $require_context = false;

	// @codingStandardsIgnoreStart
	protected static $_idZones = [];
	protected static $cache_iso_by_id = [];
	static $country_request = [];
	public $id;
	/** @var int Zone id which country belongs */
	public $id_zone;
	/** @var int Currency id which country belongs */
	public $id_currency;
	/** @var string 2 letters iso code */
	public $iso_code;
	/** @var int international call prefix */
	public $call_prefix;
	public $generated;
	/** @var string Name */
	public $name;
	/** @var bool Contain states */
	public $contains_states;
	/** @var bool Need identification number dni/nif/nie */
	public $need_identification_number;
	/** @var bool Need Zip Code */
	public $need_zip_code;
	/** @var string Zip Code Format */
	public $zip_code_format;
	/** @var bool Display or not the tax incl./tax excl. mention in the front office */
	public $display_tax_label = true;
	/** @var bool Status for delivery */
	public $active = true;
	// @codingStandardsIgnoreEnd
	/** @var bool Les numeros de pieces clients portent un prefixe (DE, FA...) dans ce pays. Meta. */
	public $require_prefix = true;
	/** @var bool La numerotation des pieces repart a 1 a chaque annee. Meta. */
	public $reset_yearly = true;

	/** @var bool Table <prefix>country_meta verifiee pendant cette requete. */
	protected static $metaTableChecked = false;

	public $currency_name;

	/**
	 * @see PhenyxObjectModel::$definition
	 */
	public static $definition = [
		'table'        => 'country',
		'primary'      => 'id_country',
		'have_meta'    => true,
		'multilang'    => true,
		'fields'       => [
			'id_zone'                    => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
			'id_currency'                => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId'],
			'call_prefix'                => ['type' => self::TYPE_INT, 'validate' => 'isInt'],
			'iso_code'                   => ['type' => self::TYPE_STRING, 'validate' => 'isLanguageIsoCode', 'required' => true, 'size' => 3],
			'active'                     => ['type' => self::TYPE_BOOL, 'validate' => 'isBool'],
			'contains_states'            => ['type' => self::TYPE_BOOL, 'validate' => 'isBool', 'required' => true],
			'need_identification_number' => ['type' => self::TYPE_BOOL, 'validate' => 'isBool', 'required' => true],
			'need_zip_code'              => ['type' => self::TYPE_BOOL, 'validate' => 'isBool'],
			'zip_code_format'            => ['type' => self::TYPE_STRING, 'validate' => 'isZipCodeFormat'],
			'display_tax_label'          => ['type' => self::TYPE_BOOL, 'validate' => 'isBool', 'required' => true],

			/* Lang fields */
			'generated'                  => ['type' => self::TYPE_BOOL, 'lang' => true],
			'name'                       => ['type' => self::TYPE_STRING, 'lang' => true, 'validate' => 'isGenericName', 'required' => true, 'size' => 64],
			 /* Meta fields */
            'require_prefix'             => ['type' => self::TYPE_BOOL, 'validate' => 'isBool', 'meta' => true],
            'reset_yearly'               => ['type' => self::TYPE_BOOL, 'validate' => 'isBool', 'meta' => true],
		],
		'associations' => [
			'zone'     => ['type' => self::HAS_ONE],
			'currency' => ['type' => self::HAS_ONE],
		],
	];

	public function __construct($id = null, $idLang = null) {

		static::ensureMetaTable();
		parent::__construct($id, $idLang);

		if ($this->id) {
			$this->currency_name = $this->getCurencyName();
		}

	}

	public static function buildObject($id, $id_lang = null, $className = null) {

		static::ensureMetaTable();
		$objectData = parent::buildObject($id, $id_lang, $className);
		$objectData['currency_name'] = Country::getStaticCurencyName($id);

		return PhenyxTool::getInstance()->jsonDecode(PhenyxTool::getInstance()->jsonEncode($objectData));
	}

	/**
	 * Cree <prefix>country_meta si elle manque (17/12/2026).
	 *
	 * `have_meta` fait lire chaque pays par un LEFT JOIN sur country_meta :
	 * sans la table, tout chargement de pays tombe en erreur SQL. Les sites
	 * existants ne l'ont pas ; on la cree, avec une ligne par pays (prefixe
	 * obligatoire, remise a zero annuelle : la regle francaise, historique).
	 *
	 * ⚠️ PANNE DU 17/12/2026 (ephenyx.io, memoire epuisee dans Company.php) :
	 * la premiere version posait un drapeau par Configuration::updateValue().
	 * Or app/config.inc.php charge le pays par defaut (Country::buildObject)
	 * AVANT Company::initialize(). updateValue() fait new Configuration(),
	 * dont buildContext() appelle Company::initialize() faute de societe dans
	 * le contexte, et la societe se reconstruisait sans fin.
	 * Cette methode ne touche donc PLUS au contexte ni a aucun ObjectModel :
	 * uniquement Db, une requete SHOW TABLES par processus.
	 */
	public static function ensureMetaTable() {

		if (static::$metaTableChecked) {
			return;
		}

		static::$metaTableChecked = true;
		$db = Db::getInstance();
		$exists = $db->executeS('SHOW TABLES LIKE \'' . _DB_PREFIX_ . 'country_meta\'');

		if (!empty($exists)) {
			return;
		}

		$ok = $db->execute(
			'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'country_meta` (
				`id_country` int(10) unsigned NOT NULL,
				`require_prefix` tinyint(1) unsigned NOT NULL DEFAULT 1,
				`reset_yearly` tinyint(1) unsigned NOT NULL DEFAULT 1,
				PRIMARY KEY (`id_country`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci'
		);

		if ($ok) {
			$db->execute(
				'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'country_meta` (`id_country`, `require_prefix`, `reset_yearly`)
				SELECT `id_country`, 1, 1 FROM `' . _DB_PREFIX_ . 'country`'
			);
		}

	}

	/**
	 * Regles de numerotation des pieces pour un pays (metas), avec les
	 * valeurs historiques quand le pays n'a pas de ligne meta.
	 *
	 * @return array ['require_prefix' => bool, 'reset_yearly' => bool]
	 */
	public static function getNumberingRules($idCountry) {

		static::ensureMetaTable();
		$row = (int) $idCountry > 0 ? Db::getInstance(_EPH_USE_SQL_SLAVE_)->getRow(
			(new DbQuery())
				->select('`require_prefix`, `reset_yearly`')
				->from('country_meta')
				->where('`id_country` = ' . (int) $idCountry)
		) : false;

		return [
			'require_prefix' => is_array($row) ? (bool) $row['require_prefix'] : true,
			'reset_yearly'   => is_array($row) ? (bool) $row['reset_yearly'] : true,
		];
	}

	/** @var array Devise par pays, mémoïsée : relue huit fois par page au profilage. */
	protected static $memoNomDevise = [];

	public function getCurencyName() {

		return static::getStaticCurencyName($this->id);
	}

	public static function getStaticCurencyName($id) {

		$id = (int) $id;

		if (!array_key_exists($id, static::$memoNomDevise)) {
			static::$memoNomDevise[$id] = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
				(new DbQuery())
					->select('name')
					->from('country_currency')
					->where('`id_country` = ' . $id)
			);
		}

		return static::$memoNomDevise[$id];
	}

	/**
	 * @param int $idCompany
	 * @param int $idLang
	 *
	 * @return array|false|mysqli_result|null|PDOStatement|resource
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function getCountriesByIdShop($idCompany, $idLang) {

		return Db::getInstance(_EPH_USE_SQL_SLAVE_)->executeS(
			(new DbQuery())
				->select('*')
				->from('country', 'c')
				->leftJoin('country_lang', 'cl', 'cl.`id_country` = c.`id_country` AND  cl.`id_lang` = ' . (int) $idLang)
		);
	}

	/**
	 * Get a country ID with its iso code
	 *
	 * @param string $isoCode Country iso code
	 * @param bool   $active  return only active coutries
	 *
	 * @return int Country ID
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function getByIso($isoCode, $active = false) {

		if (!Validate::isLanguageIsoCode($isoCode)) {
			die(Tools::displayError());
		}

		$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getRow(
			(new DbQuery())
				->select('`id_country`')
				->from('country')
				->where('`iso_code` = \'' . pSQL(strtoupper($isoCode)) . '\'')
				->where($active ? '`active` = 1' : '')
		);

		if (isset($result['id_country'])) {
			return (int) $result['id_country'];
		}

		return false;
	}

	/**
	 * @param int $idCountry
	 *
	 * @return bool|int
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function getIdZone($idCountry) {

		if (!Validate::isUnsignedId($idCountry)) {
			die(Tools::displayError());
		}

		if (isset(static::$_idZones[$idCountry])) {
			return (int) static::$_idZones[$idCountry];
		}

		$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getRow(
			(new DbQuery())
				->select('`id_zone`')
				->from('country')
				->where('`id_country` = ' . (int) $idCountry)
		);

		if (isset($result['id_zone'])) {
			static::$_idZones[$idCountry] = (int) $result['id_zone'];

			return (int) $result['id_zone'];
		}

		return false;
	}

	public static function isCeeMember($idCountry) {

		if (!Validate::isUnsignedId($idCountry)) {
			return false;
		}

		$country = new Country($idCountry);

		$zone = new Zone($country->id_zone);

		return $zone->cee;

	}

	/**
	 * Get a country name with its ID
	 *
	 * @param int $idLang    Language ID
	 * @param int $idCountry Country ID
	 *
	 * @return string Country name
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public static function getNameById($idLang, $idCountry) {

		$key = 'country_getNameById_' . $idCountry . '_' . $idLang;

		if (!CacheApi::isStored($key)) {
			$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
				(new DbQuery())
					->select('`name`')
					->from('country_lang')
					->where('`id_lang` = ' . (int) $idLang)
					->where('`id_country` = ' . (int) $idCountry)
			);
			CacheApi::store($key, $result);

			return $result;
		}

		return CacheApi::retrieve($key);
	}

	public static function getIsoCodebyId($idCountry) {

		$key = 'country_getIsoCodeById_' . $idCountry;

		if (!CacheApi::isStored($key)) {
			$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
				(new DbQuery())
					->select('`iso_code`')
					->from('country')
					->where('`id_country` = ' . (int) $idCountry)
			);
			CacheApi::store($key, $result);

			return $result;
		}

		return CacheApi::retrieve($key);

	}

	public static function getStateNameById($idState) {

		$key = 'country_getStateNameById_' . $idState;

		if (!CacheApi::isStored($key)) {
			$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
				(new DbQuery())
					->select('`name`')
					->from('state')
					->where('`id_state` = ' . (int) $idState)
			);
			CacheApi::store($key, $result);

			return $result;
		}

		return CacheApi::retrieve($key);
	}

	/**
	 * Get a country iso with its ID
	 *
	 * @param int $idCountry Country ID
	 *
	 * @return string Country iso
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public static function getIsoById($idCountry) {

		// @codingStandardsIgnoreStart

		if (!isset(Country::$cache_iso_by_id[$idCountry])) {
			Country::$cache_iso_by_id[$idCountry] = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
				(new DbQuery())
					->select('`iso_code`')
					->from('country')
					->where('`id_country` = ' . (int) $idCountry)
			);
		}

		if (isset(Country::$cache_iso_by_id[$idCountry])) {
			return Country::$cache_iso_by_id[$idCountry];
		}

		// @codingStandardsIgnoreEnd

		return false;
	}

	/**
	 * Get a country id with its name
	 *
	 * @param int    $idLang  Language ID
	 * @param string $country Country Name
	 *
	 * @return int Country ID
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function getIdByName($country, $idLang = null) {

		$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getRow(
			(new DbQuery())
				->select('`id_country`')
				->from('country_lang')
				->where('`name` = \'' . pSQL($country) . '\'')
				->where($idLang ? '`id_lang` = ' . (int) $idLang : '')
		);

		if (isset($result['id_country'])) {
			return (int) $result['id_country'];
		}

		return false;
	}

	/**
	 * @param int $idCountry
	 *
	 * @return bool
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public static function getNeedZipCode($idCountry) {

		if (!(int) $idCountry) {
			return false;
		}

		return (bool) Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
			(new DbQuery())
				->select('`need_zip_code`')
				->from('country')
				->where('`id_country` = ' . (int) $idCountry)
		);
	}

	/**
	 * @param int $idCountry
	 *
	 * @return bool|false|null|string
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public static function getZipCodeFormat($idCountry) {

		if (!(int) $idCountry) {
			return false;
		}

		$zipCodeFormat = Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
			(new DbQuery())
				->select('`zip_code_format`')
				->from('country')
				->where('`id_country` = ' . (int) $idCountry)
		);

		if (isset($zipCodeFormat) && $zipCodeFormat) {
			return $zipCodeFormat;
		}

		return false;
	}

	/**
	 * Returns the default country Id
	 *
	 * @deprecated 1.0.0 use $context->country->id instead
	 * @return int default country id
	 */
	public static function getDefaultCountryId() {

		$this->context->_tools->displayAsDeprecated();

		return Context::getContext()->country->id;
	}

	/**
	 * @param int $idZone
	 * @param int $idLang
	 *
	 * @return array|false|mysqli_result|null|PDOStatement|resource
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function getCountriesByZoneId($idZone, $idLang) {

		if (empty($idZone) || empty($idLang)) {
			die(Tools::displayError());
		}

		return Db::getInstance(_EPH_USE_SQL_SLAVE_)->executeS(
			(new DbQuery())
				->select('c.*, cl.*')
				->from('country', 'c')
				->leftJoin('state', 's', 's.`id_country` = c.`id_country`')
				->leftJoin('country_lang', 'cl', 'c.`id_country` = cl.`id_country` AND cl.`id_lang` = ' . (int) $idLang)
				->where('c.`id_zone` = ' . (int) $idZone . ' OR s.`id_zone` = ' . (int) $idZone)
		);
	}

	/**
	 * @param int $idCountry
	 *
	 * @return bool
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public static function containsStates($idCountry) {

		return (bool) Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
			(new DbQuery())
				->select('`contains_states`')
				->from('country')
				->where('`id_country` = ' . (int) $idCountry)
		);
	}

	/**
	 * @return bool
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxDatabaseExceptionException
	 */
	public function delete() {

		if (!parent::delete()) {
			return false;
		}

		return Db::getInstance()->delete('cart_rule_country', '`id_country` = ' . (int) $this->id);
	}

	/**
	 * @return bool
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public function isNeedDni() {

		return Country::isNeedDniByCountryId($this->id);
	}

	/**
	 * @param int $idCountry
	 *
	 * @return bool
	 *
	 * @since 2.1.0.0
	 * @throws PhenyxException
	 */
	public static function isNeedDniByCountryId($idCountry) {

		return (bool) Db::getInstance(_EPH_USE_SQL_SLAVE_)->getValue(
			(new DbQuery())
				->select('`need_identification_number`')
				->from('country')
				->where('`id_country` = ' . (int) $idCountry)
		);
	}

	/**
	 * @param array $idsCountries
	 * @param int   $idZone
	 *
	 * @return bool
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public function affectZoneToSelection($idsCountries, $idZone) {

		// cast every array values to int (security)
		$idsCountries = array_map('intval', $idsCountries);

		return Db::getInstance()->update(
			'country',
			[
				'id_zone' => (int) $idZone,
			],
			'`id_country` IN (' . implode(',', $idsCountries) . ')'
		);
	}

	/**
	 * Replace letters of zip code format And check this format on the zip code
	 *
	 * @param string $zipCode
	 *
	 * @return bool
	 *
	 * @since 2.1.0.0
	 */
	public function checkZipCode($zipCode) {

		$zipRegexp = '/^' . $this->zip_code_format . '$/ui';
		$zipRegexp = str_replace(' ', '( |)', $zipRegexp);
		$zipRegexp = str_replace('-', '(-|)', $zipRegexp);
		$zipRegexp = str_replace('N', '[0-9]', $zipRegexp);
		$zipRegexp = str_replace('L', '[a-zA-Z]', $zipRegexp);
		$zipRegexp = str_replace('C', $this->iso_code, $zipRegexp);

		return (bool) preg_match($zipRegexp, $zipCode);
	}

	/**
	 * @param bool $autoDate
	 * @param bool $nullValues
	 *
	 * @return bool
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public function add($autoDate = true, $nullValues = false) {

		$return = parent::add($autoDate, $nullValues) && static::addPluginRestrictions([], [['id_country' => $this->id]], []);

		return $return;
	}

	/**
	 * @param array $companys
	 * @param array $countries
	 * @param array $plugins
	 *
	 * @return bool
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function addPluginRestrictions(array $companys = [], array $countries = [], array $plugins = []) {

		if (!count($countries)) {
			$countries = Country::getCountries((int) Context::getContext()->cookie->id_lang);
		}

		if (!count($plugins)) {
			$plugins = Plugin::getPaymentPlugins();
		}

		$insert = [];

		foreach ($companys as $idCompany) {

			foreach ($countries as $country) {

				foreach ($plugins as $plugin) {
					$insert[] = [
						'id_plugin'  => (int) $plugin['id_plugin'],
						'id_country' => (int) $country['id_country'],
					];
				}

			}

		}

		if (!empty($insert)) {
			return Db::getInstance()->insert('plugin_country', $insert, false, true, Db::INSERT_IGNORE);
		} else {
			return true;
		}

	}

	/**
	 * @brief   Return available countries
	 *
	 * @param int  $idLang        Language ID
	 * @param bool $active        return only active countries
	 * @param bool $containStates return only country with states
	 * @param bool $listStates    Include the states list with the returned list
	 *
	 * @return array Countries and corresponding zones
	 *
	 * @throws PhenyxDatabaseExceptionException
	 * @throws PhenyxException
	 * @since 2.1.0.0
	 */
	public static function getCountries($idLang, $active = false, $containStates = false, $listStates = true) {

		$countries = [];
		$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->executeS(
			(new DbQuery())
				->select('cl.*, c.*, cl.`name` AS `country`, z.`name` AS `zone`')
				->from('country', 'c')
				->leftJoin('country_lang', 'cl', 'c.`id_country` = cl.`id_country` AND cl.`id_lang` = ' . (int) $idLang)
				->leftJoin('zone', 'z', 'z.`id_zone` = c.`id_zone`')
				->where($active ? 'c.`active` = 1' : '')
				->where($containStates ? 'c.`contains_states` = ' . (int) $containStates : '')
				->orderBy('cl.`name` ASC')
		);

		foreach ($result as $row) {
			$countries[$row['id_country']] = $row;
		}

		if ($listStates) {
			$result = Db::getInstance(_EPH_USE_SQL_SLAVE_)->executeS(
				(new DbQuery())
					->select('*')
					->from('state')
					->orderBy('`name` ASC')
			);

			foreach ($result as $row) {

				if (isset($countries[$row['id_country']]) && $row['active'] == 1) {
					/* Does not keep the state if its country has been disabled and not selected */
					$countries[$row['id_country']]['states'][] = $row;
				}

			}

		}

		return $countries;
	}

}
