<?php


namespace EphenyxDigital\EphenyxCore;

/*
 * ─── 2026-12-01 : LA SESSION NE BLOQUE PLUS LES REQUETES PARALLELES ───
 *
 * Avant : session_start() (gestionnaire « files » de PHP) sans jamais de
 * session_write_close(). Le fichier de session restait VERROUILLE jusqu'a la
 * fin de chaque requete. Or le back office lance plusieurs appels en meme
 * temps (onglet, formulaire, notifications, chat...) : ils s'executaient un
 * par un, chacun relisant ~700 Ko de session. Mesure : une ouverture de
 * reglages composer (1,8 s de travail) restait 25,7 s « en attente du serveur ».
 *
 * Maintenant :
 *  - a l'ouverture, on lit la session puis on relache le verrou aussitot ;
 *  - set()/remove()... modifient la copie locale ET notent l'operation ;
 *  - en fin de requete (shutdown), on rouvre la session un instant, on rejoue
 *    UNIQUEMENT nos operations sur la version fraiche (les ecritures des autres
 *    requetes sont preservees), puis on referme.
 * L'API publique est inchangee.
 */
class PhenyxSession extends PhenyxServices {

    const SESSION_NAMESPACE = 'phenyx_digital';

    protected static $instance;

    public $session_namspace;

    /** @var array copie locale du namespace */
    protected $data = [];

    /** @var array operations a rejouer : [type, cle, valeur] */
    protected $pending = [];

    /** @var string */
    protected $sid = '';

    protected $shutdownRegistered = false;

    public function __construct($session_namspace = null) {

        if (!is_null($session_namspace)) {

            $this->session_namspace = $session_namspace;
        } else {

            $this->session_namspace = self::SESSION_NAMESPACE;
        }

        if (isset($_SERVER['HTTP_X_SID'])) {

            session_id($_SERVER['HTTP_X_SID']);

        } else

        if (isset($_GET['_sid'])) {

            session_id($_GET['_sid']);
        }

        session_set_cookie_params(0);

        @session_start();

        if (empty($_SESSION[self::SESSION_NAMESPACE]) || !is_array($_SESSION[self::SESSION_NAMESPACE])) {
            $_SESSION[self::SESSION_NAMESPACE] = [];
        }

        $this->data = $_SESSION[self::SESSION_NAMESPACE];
        $this->sid = session_id();

        // Verrou relache immediatement : les autres requetes de l'employe ne patientent plus.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // 2026-12-01 : purge unique des cles devenues inutiles.
        //  - cnfig_* / hasKey_* : ancien cache de Configuration, jamais relu ;
        //  - HookPerformance / pluginPerformance : mesures du mode profilage.
        $this->purgeObsoleteKeys();

        // La session sera rouverte en fin de requete pour enregistrer nos
        // modifications ; or PHP 8 refuse session_start() une fois les en-tetes
        // partis. Un tampon de sortie les retient : les fonctions de shutdown
        // s'executent AVANT que PHP ne vide les tampons.
        if (!headers_sent()) {
            ob_start();
        }

    }

    protected function purgeObsoleteKeys() {

        $profiling = (defined('_EPH_ADMIN_DEBUG_PROFILING_') && _EPH_ADMIN_DEBUG_PROFILING_)
            || (defined('_EPH_DEBUG_PROFILING_') && _EPH_DEBUG_PROFILING_);
        $hasConfig = false;

        foreach (array_keys($this->data) as $k) {

            if (str_starts_with((string) $k, 'cnfig_') || str_starts_with((string) $k, 'hasKey_')) {
                $hasConfig = true;
                break;
            }

        }

        if ($hasConfig) {
            $this->removeStartingKey('cnfig_');
            $this->removeStartingKey('hasKey_');
        }

        // Donnees globales qui n'ont rien a faire en session (deplacees en cache de requete).
        foreach (['hook_plugin_list', 'ph_ecommerce_displayBackOfficeFooter'] as $k) {

            if (array_key_exists($k, $this->data)) {
                $this->remove($k);
            }

        }

        if (!$profiling) {

            foreach (['HookPerformance', 'pluginPerformance'] as $k) {

                if (array_key_exists($k, $this->data)) {
                    $this->remove($k);
                }

            }

        }

    }

    public static function getInstance() {

        if (!isset(static::$instance)) {
            static::$instance = new PhenyxSession();
        }

        return static::$instance;
    }

    protected function record($type, $key, $value = null) {

        $this->pending[] = [$type, $key, $value];

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function([$this, 'persist']);
        }

    }

    public function get($key) {

        return isset($this->data[$key]) ? $this->data[$key] : null;
    }

    public function set($key, $value) {

        $this->data[$key] = $value;
        $this->record('set', $key, $value);
    }

    public function remove($key) {

        unset($this->data[$key]);
        $this->record('unset', $key);
    }

    public function removeStartingKey($key) {

        foreach ($this->data as $k => $value) {

            if (str_starts_with($k, $key)) {
                unset($this->data[$k]);
            }

        }

        $this->record('prefix', $key);
    }

    public function removeEndByKey($key) {

        foreach ($this->data as $k => $value) {

            if (str_ends_with($k, $key)) {
                unset($this->data[$k]);
            }

        }

        $this->record('suffix', $key);
    }

    /**
     * Rouvre la session sans renvoyer d'en-tetes (possible meme si la reponse
     * est deja partie), rejoue nos operations sur la version fraiche, referme.
     */
    public function persist() {

        if (empty($this->pending) || $this->sid === '') {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];

        if (session_status() !== PHP_SESSION_ACTIVE) {
            // Pas de cookie ni d'en-tete cache a renvoyer : le cookie existe deja.
            @ini_set('session.use_cookies', '0');
            @ini_set('session.use_only_cookies', '0');
            @ini_set('session.use_trans_sid', '0');
            @ini_set('session.cache_limiter', '');
            // Apres session_write_close(), PHP garde l'identifiant : ne le reaffecter
            // que s'il differe (session_id() refuse une fois les en-tetes envoyes).
            if (session_id() !== $this->sid) {
                @session_id($this->sid);
            }

            if (headers_sent() || !@session_start()) {
                error_log('PhenyxSession::persist : session non enregistree (en-tetes deja envoyes) - cles : '
                    . implode(', ', array_unique(array_map(function ($op) { return $op[1]; }, $pending))));
                return;
            }

        }

        if (empty($_SESSION[self::SESSION_NAMESPACE]) || !is_array($_SESSION[self::SESSION_NAMESPACE])) {
            $_SESSION[self::SESSION_NAMESPACE] = [];
        }

        $ns = &$_SESSION[self::SESSION_NAMESPACE];

        foreach ($pending as $op) {
            list($type, $key, $value) = $op;

            switch ($type) {
                case 'set':
                    $ns[$key] = $value;
                    break;
                case 'unset':
                    unset($ns[$key]);
                    break;
                case 'prefix':
                    foreach (array_keys($ns) as $k) {
                        if (str_starts_with($k, $key)) {
                            unset($ns[$k]);
                        }
                    }
                    break;
                case 'suffix':
                    foreach (array_keys($ns) as $k) {
                        if (str_ends_with($k, $key)) {
                            unset($ns[$k]);
                        }
                    }
                    break;
            }

        }

        unset($ns);
        session_write_close();
    }

    public function getSessionValues() {
        ini_set('memory_limit', '-1');
        $result = [];

        foreach ($this->data as $key => $value) {

            if (is_array($value)) {
                $result[$key] = $value;
            } else

            if (Validate::isJSON($value)) {
                $result[$key] = Tools::jsonDecode($value, true);
            } else {
                $result[$key] = $value;
            }

        }

        ksort($result);
        return $result;
    }

    public function destroy() {

        $this->pending = [];
        $this->data = [];

        if (session_status() !== PHP_SESSION_ACTIVE && $this->sid !== '') {
            @ini_set('session.use_cookies', '0');
            @ini_set('session.cache_limiter', '');
            if (session_id() !== $this->sid) {
                @session_id($this->sid);
            }
            @session_start();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

    }
	
	 public function getId() {

        return $this->sid !== '' ? $this->sid : session_id();
    }

}
