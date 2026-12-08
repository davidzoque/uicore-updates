<?php
/**
 * Plugin Name: UiCore Updates
 * Plugin URI:  https://github.com/davidzoque/uicore-updates
 * Description: Shows UiCore Pro theme updates (including white-label themes) as regular WordPress updates, so they appear in Dashboard > Updates and in Modular DS. After the theme updates, it installs the bundled UiCore Framework, rebuilds the theme CSS and JS over HTTPS and clears the caches within seconds.
 * Version:     1.1.1
 * Author:      Dox Studio
 * Author URI:  https://doxstudio.com
 * License:     GPL-2.0+
 * Update URI:  https://github.com/davidzoque/uicore-updates
 * Requires at least: 6.5
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOX_UU_VERSION', '1.1.1' );
define( 'DOX_UU_FILE', __FILE__ );

// ─── Auto-actualizaciones desde GitHub (Plugin Update Checker) ────────────────
// El plugin lee un info.json estático que el workflow adjunta a cada release.
// Esa descarga sale de github.com y no cuenta contra el límite de 60 peticiones
// por hora de la API REST de GitHub, que se agotaría con muchas webs en la misma
// IP. La ruta larga hace que PUC use el modo JSON y no el modo GitHub. El slug no
// cambia, así que la opción guardada external_updates-uicore-updates se conserva.
$dox_uu_puc = __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';
if ( file_exists( $dox_uu_puc ) ) {
	require_once $dox_uu_puc;
	$dox_uu_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/davidzoque/uicore-updates/releases/latest/download/info.json',
		__FILE__,
		'uicore-updates'
	);
}

// Hide My WP trae su propia copia de esta misma versión del actualizador, pero
// sin Parsedown. Si la suya se carga antes, leer una release con notas da un
// error fatal ("Class Parsedown not found"). El modo JSON actual no usa
// Parsedown, pero se deja como red de seguridad. Nuestra copia de Parsedown y del
// lector de readme se carga solo cuando alguien las pide y todavía no existen,
// así que no cuesta nada en las visitas normales.
spl_autoload_register(
	function ( $class ) {
		$map = array(
			'Parsedown'       => '/vendor/plugin-update-checker/vendor/Parsedown.php',
			'PucReadmeParser' => '/vendor/plugin-update-checker/vendor/PucReadmeParser.php',
		);
		if ( isset( $map[ $class ] ) && file_exists( __DIR__ . $map[ $class ] ) ) {
			require_once __DIR__ . $map[ $class ];
		}
	}
);

// La versión publicada de UiCore Pro. La API de cada web lleva el nombre de su
// marca blanca (/v1/<nombre-del-tema>) y ahí /updates devuelve
// siempre 1.0.0; la de verdad está en la ruta de UiCore Pro.
define( 'DOX_UU_LATEST_URL', 'https://api.uicore.co/v1/uicore-pro/updates' );

// En la lista de actualizaciones va este marcador en vez del enlace real de
// descarga, que lleva el token de la licencia. Modular DS sincroniza esa lista
// con sus servidores y el token no tiene por qué salir de la web.
define( 'DOX_UU_PACKAGE', 'uicore-updates://theme' );

// Plugins que vienen dentro del tema (inc/plugins/<slug>.zip) y que el botón
// Update de UiCore reinstala después del tema. Element Pack y MetForm Pro solo
// si están activos, igual que hace UiCore.
const DOX_UU_BUNDLED = array(
	'bdthemes-element-pack/bdthemes-element-pack.php' => array( 'slug' => 'bdthemes-element-pack', 'only_if_active' => true ),
	'metform-pro/metform-pro.php'                     => array( 'slug' => 'metform-pro', 'only_if_active' => true ),
	'uicore-framework/plugin.php'                     => array( 'slug' => 'uicore-framework', 'only_if_active' => false ),
);

/**
 * True si el tema activo es UiCore Pro (o una marca blanca suya). Es un plugin
 * público: nada de lo que hace debe tocar otros temas. El tema padre de UiCore
 * Pro define _uicore_pro() en inc/setup.php.
 *
 * @return bool
 */
function dox_uu_is_uicore_pro() {
	return function_exists( '_uicore_pro' ) && _uicore_pro();
}

/**
 * El tema padre si es un tema UiCore conectado a su licencia; si no, null.
 *
 * @return WP_Theme|null
 */
function dox_uu_theme() {
	if ( ! dox_uu_is_uicore_pro() || ! defined( 'UICORE_API' ) || ! class_exists( '\UiCore\Helper' ) ) {
		return null;
	}
	$connect = \UiCore\Helper::handle_connect( 'get' );
	if ( empty( $connect['token'] ) ) {
		return null;
	}
	$theme = wp_get_theme( get_template() );
	return $theme->exists() ? $theme : null;
}

/**
 * Última versión publicada, guardada 6 horas (1 hora si la API falla).
 *
 * @param bool $allow_remote false para no llamar a la API si no está en caché.
 * @return string
 */
function dox_uu_latest_version( $allow_remote = true ) {
	$cached = get_site_transient( 'dox_uu_latest' );
	if ( false !== $cached ) {
		return (string) $cached;
	}
	// En una visita normal no se llama a la API: el filtro de lectura corre en
	// cualquier petición y una API lenta retrasaría la página del visitante.
	if ( ! $allow_remote ) {
		return '';
	}
	$latest   = '';
	$response = wp_remote_get( DOX_UU_LATEST_URL, array( 'timeout' => 10 ) );
	if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['last_v'] ) && preg_match( '/^\d+(\.\d+)+$/', $body['last_v'] ) ) {
			$latest = $body['last_v'];
		}
	}
	set_site_transient( 'dox_uu_latest', $latest, $latest ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
	return $latest;
}

/**
 * Añade el tema a la lista de actualizaciones de WordPress cuando hay versión nueva.
 * Va en los dos filtros: al guardar la lista y al leerla. El de lectura cubre que
 * la lista se pierda (Redis compartido que otra web vacía) o que la lea alguien
 * que no la refresca, como Modular DS.
 *
 * @param mixed $transient    Lista de actualizaciones de temas.
 * @param bool  $allow_remote false en el filtro de lectura (sin llamar a la API).
 * @return mixed
 */
function dox_uu_inject_update( $transient, $allow_remote = true ) {
	if ( ! is_object( $transient ) ) {
		return $transient;
	}
	$theme = dox_uu_theme();
	if ( ! $theme ) {
		return $transient;
	}
	$slug    = $theme->get_stylesheet();
	$latest  = dox_uu_latest_version( $allow_remote );
	$current = $theme->get( 'Version' );

	// Entrada nuestra que ya no hace falta (el tema se actualizó por otra vía y la
	// lista todavía no se refrescó): saldría el aviso viejo aunque ya esté al día.
	$ours = isset( $transient->response[ $slug ] ) && is_array( $transient->response[ $slug ] )
		&& DOX_UU_PACKAGE === ( $transient->response[ $slug ]['package'] ?? '' );

	// Sin versión publicada conocida no se añade nada, pero sí se quita lo nuestro
	// que ya está instalado o por debajo de lo instalado.
	if ( '' === $latest ) {
		if ( $ours && version_compare( (string) ( $transient->response[ $slug ]['new_version'] ?? '0' ), (string) $current, '<=' ) ) {
			unset( $transient->response[ $slug ] );
		}
		return $transient;
	}

	if ( version_compare( $current, $latest, '<' ) ) {
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		$transient->response[ $slug ] = array(
			'theme'        => $slug,
			'new_version'  => $latest,
			'url'          => admin_url( 'admin.php?page=uicore#/updates' ),
			'package'      => DOX_UU_PACKAGE,
			'requires'     => '',
			'requires_php' => '',
		);
		if ( isset( $transient->no_update ) && is_array( $transient->no_update ) ) {
			unset( $transient->no_update[ $slug ] );
		}
	} elseif ( $ours ) {
		unset( $transient->response[ $slug ] );
	}
	return $transient;
}
add_filter(
	'pre_set_site_transient_update_themes',
	function ( $transient ) {
		return dox_uu_inject_update( $transient, true );
	}
);
add_filter(
	'site_transient_update_themes',
	function ( $transient ) {
		return dox_uu_inject_update( $transient, false );
	}
);

/**
 * Cambia el marcador por la descarga real, con el mismo enlace que usa el botón
 * Update de UiCore. El zip ya trae la carpeta con el nombre de la marca blanca.
 *
 * También anota qué tema se actualiza con un paquete de UiCore, para que
 * dox_uu_check_source() deje pasar ese y solo ese.
 *
 * @param bool|string|WP_Error $reply      Respuesta previa.
 * @param string               $package    Paquete pedido.
 * @param WP_Upgrader|null     $upgrader   Actualizador.
 * @param array                $hook_extra Datos de la actualización.
 * @return bool|string|WP_Error
 */
function dox_uu_pre_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
	$updating = isset( $hook_extra['theme'] ) ? (string) $hook_extra['theme'] : '';

	if ( DOX_UU_PACKAGE !== $package ) {
		// Si algún día UiCore publica sus actualizaciones por la vía normal de
		// WordPress, su paquete vendrá de uicore.co y también vale.
		$host = (string) wp_parse_url( (string) $package, PHP_URL_HOST );
		if ( '' !== $updating && ( 'uicore.co' === $host || '.uicore.co' === substr( $host, -10 ) ) ) {
			dox_uu_served_package( $updating );
		}
		return $reply;
	}
	$theme = dox_uu_theme();
	if ( ! $theme ) {
		return new WP_Error( 'dox_uu_not_connected', __( 'The UiCore theme is not connected to its license.', 'uicore-updates' ) );
	}
	// La ruta se arma con el nombre del tema y no con UICORE_API: esa constante
	// depende del momento en que carga UiCore y, dentro de una petición de Modular
	// DS, valía /v1/uicore-pro, que entrega el tema sin marca blanca (carpeta
	// uicore-pro).
	$connect = \UiCore\Helper::handle_connect( 'get' );
	$url     = add_query_arg(
		array(
			'secret'    => $connect['token'],
			'url'       => $connect['url'],
			'local_url' => home_url(),
		),
		'https://api.uicore.co/v1/' . rawurlencode( dox_uu_api_slug( $theme ) ) . '/main/d'
	);
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$file = download_url( $url, 300 );
	if ( ! is_wp_error( $file ) ) {
		dox_uu_served_package( '' !== $updating ? $updating : get_template() );
	}
	return $file;
}
add_filter( 'upgrader_pre_download', 'dox_uu_pre_download', 10, 4 );

/**
 * Temas de esta petición cuyo paquete viene de UiCore. Lo lee
 * dox_uu_check_source() para no dejar que otro origen pise el tema.
 *
 * @param string $mark  Tema a marcar.
 * @param string $check Tema a consultar.
 * @return bool
 */
function dox_uu_served_package( $mark = '', $check = '' ) {
	static $served = array();
	if ( '' !== $mark ) {
		$served[ $mark ] = true;
	}
	return '' !== $check && ! empty( $served[ $check ] );
}

/**
 * Nombre del tema en la API de UiCore: el de la marca blanca, que coincide
 * con la carpeta del tema.
 *
 * @param WP_Theme $theme Tema padre.
 * @return string
 */
function dox_uu_api_slug( $theme ) {
	$slug = (string) $theme->get( 'TextDomain' );
	if ( '' === $slug ) {
		$slug = $theme->get_stylesheet();
	}
	return preg_replace( '/-child$/', '', $slug );
}

/**
 * Seguro: si el zip no trae la carpeta del tema instalado, se cancela antes de
 * que WordPress borre la carpeta vieja. Al actualizar un tema, WordPress borra
 * siempre la carpeta anterior, aunque el zip venga con otro nombre, y el tema
 * hijo se quedaría sin tema padre.
 *
 * @param string|WP_Error $source        Carpeta descomprimida.
 * @param string          $remote_source Carpeta temporal.
 * @param WP_Upgrader     $upgrader      Actualizador.
 * @param array           $hook_extra    Datos de la actualización.
 * @return string|WP_Error
 */
function dox_uu_check_source( $source, $remote_source, $upgrader, $hook_extra = array() ) {
	// Plugin público: con otro tema activo no se mete en sus actualizaciones.
	if ( is_wp_error( $source ) || ! ( $upgrader instanceof Theme_Upgrader ) || ! dox_uu_is_uicore_pro() ) {
		return $source;
	}
	$template = get_template();
	if ( empty( $hook_extra['theme'] ) || $template !== $hook_extra['theme'] ) {
		return $source;
	}
	// El tema de UiCore no está en WordPress.org, así que una actualización suya
	// solo puede venir de nuestra descarga. Si el nombre de la carpeta coincide
	// con el de un tema de WordPress.org (pasa con marcas blancas tipo "agency"),
	// el check de temas de WordPress ofrecería ese tema ajeno y lo instalaría
	// encima del tema con licencia. Aquí se corta.
	if ( ! dox_uu_served_package( '', $template ) ) {
		return new WP_Error(
			'dox_uu_foreign_package',
			__( 'This theme update did not come from UiCore, so it was cancelled and the installed theme was not touched. Update the theme from Dashboard > Updates or from the theme panel.', 'uicore-updates' )
		);
	}
	if ( basename( untrailingslashit( $source ) ) !== $template ) {
		return new WP_Error(
			'dox_uu_wrong_package',
			/* translators: 1: folder in the package, 2: installed theme folder */
			sprintf( __( 'The update package contains the folder "%1$s" instead of "%2$s". The update was cancelled and the installed theme was not touched.', 'uicore-updates' ), basename( untrailingslashit( $source ) ), $template )
		);
	}
	return $source;
}
add_filter( 'upgrader_source_selection', 'dox_uu_check_source', 5, 4 );

// ─── Estado y registro ────────────────────────────────────────────────────────

/**
 * Quita una opción de la caché de opciones (y solo su clave de notoptions), para
 * leerla de nuevo de la base de datos. Vaciar todo notoptions costaría consultas
 * a las demás opciones inexistentes.
 *
 * @param string $name Nombre de la opción.
 */
function dox_uu_forget_option( $name ) {
	wp_cache_delete( $name, 'options' );
	$notoptions = wp_cache_get( 'notoptions', 'options' );
	if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
		unset( $notoptions[ $name ] );
		wp_cache_set( 'notoptions', $notoptions, 'options' );
	}
}

/**
 * Mezcla datos en la opción dox_uu_last (resultado de la última actualización).
 *
 * @param array $data Campos a guardar.
 */
function dox_uu_record( array $data ) {
	$last = get_option( 'dox_uu_last' );
	update_option( 'dox_uu_last', array_merge( is_array( $last ) ? $last : array(), $data ), false );
}

/**
 * Añade una línea al registro de dox_uu_last (máximo 30).
 *
 * @param string $message Texto corto, sin datos sensibles.
 */
function dox_uu_log( $message ) {
	$last = get_option( 'dox_uu_last' );
	$last = is_array( $last ) ? $last : array();
	$log  = isset( $last['log'] ) && is_array( $last['log'] ) ? $last['log'] : array();
	$log[] = gmdate( 'H:i:s' ) . ' ' . $message;
	$last['log'] = array_slice( $log, -30 );
	update_option( 'dox_uu_last', $last, false );
}

/**
 * Estado de la cadena pendiente; array vacío si no hay. Limpia la caché de la
 * opción porque se pudo crear en otro proceso (la consola no siempre comparte el
 * Redis de la web) y aquí seguiría cacheada como inexistente.
 *
 * @return array
 */
function dox_uu_get_pending() {
	dox_uu_forget_option( 'dox_uu_pending' );
	$pending = get_option( 'dox_uu_pending' );
	if ( ! $pending ) {
		return array();
	}
	if ( ! is_array( $pending ) ) {
		// Formato de 1.0.x: solo la hora.
		$pending = array( 'time' => (int) $pending );
	}
	return array_merge( array( 'time' => time(), 'attempts' => 0, 'installed' => false ), $pending );
}

// ─── Cadena de actualización ──────────────────────────────────────────────────

/**
 * True si la petición actual es una ruta REST de UiCore (/uicore/v1/...: el botón
 * Update del panel, el Updater del editor de sitio, el adaptador MCP). Ahí UiCore
 * instala el framework y reconstruye por su cuenta; si nos metiéramos
 * competiríamos con su paso de plugins (dos instalaciones sobre la misma carpeta). Hide My WP puede renombrar /wp-json, así
 * que se mira primero la ruta que WordPress ya resolvió.
 *
 * @return bool
 */
function dox_uu_is_panel_request() {
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return false;
	}
	$route = '';
	if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
		$route = (string) $GLOBALS['wp']->query_vars['rest_route'];
	} elseif ( ! empty( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
		$route = $_GET['rest_route'];
	} elseif ( ! empty( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
		$route = $_SERVER['REQUEST_URI'];
	}
	return false !== strpos( $route, 'uicore/v1/' );
}

/**
 * Tras actualizar el tema, arranca la cadena: instalar el framework nuevo y
 * reconstruir el CSS/JS en otra petición (en esta todavía está cargado el
 * framework viejo en memoria). Deja un cron de respaldo por si el loopback falla.
 *
 * @param WP_Upgrader $upgrader   Actualizador.
 * @param array       $hook_extra Datos de la actualización.
 */
function dox_uu_after_upgrade( $upgrader, $hook_extra ) {
	if ( empty( $hook_extra['type'] ) || 'theme' !== $hook_extra['type'] || ! dox_uu_is_uicore_pro() ) {
		return;
	}
	// Actualización fallida o cancelada (también el rechazo de dox_uu_check_source):
	// no hay nada que terminar. En bulk el resultado es el del último tema, así que
	// ahí no se mira.
	$result = is_object( $upgrader ) && isset( $upgrader->result ) ? $upgrader->result : null;
	if ( empty( $hook_extra['bulk'] ) && ( is_wp_error( $result ) || empty( $result ) ) ) {
		return;
	}
	$template = get_template();
	$themes   = isset( $hook_extra['themes'] ) ? (array) $hook_extra['themes'] : array();
	if ( isset( $hook_extra['theme'] ) ) {
		$themes[] = $hook_extra['theme'];
	}
	// Al instalar un tema (botón del panel, zip subido a mano) WordPress no manda la
	// clave 'theme': la carpeta instalada sale del resultado.
	if ( is_array( $result ) && ! empty( $result['destination_name'] ) ) {
		$themes[] = (string) $result['destination_name'];
	}
	if ( ! in_array( $template, $themes, true ) ) {
		return;
	}
	delete_site_transient( 'dox_uu_latest' );

	// Rutas REST de UiCore (botón Update del panel, Updater, MCP): él instala el
	// framework y limpia solo. Aquí solo se vacían las cachés un poco después, cuando ya terminó.
	// Una instalación de tema que no sea subir el zip a mano en update.php (REST de
	// UiCore, adaptador MCP por admin-ajax, lo que UiCore añada) viene de UiCore, que
	// sigue con sus propios pasos de plugins: aquí solo se purga después.
	$is_install = isset( $hook_extra['action'] ) && 'install' === $hook_extra['action'];
	$is_upload  = isset( $GLOBALS['pagenow'] ) && 'update.php' === $GLOBALS['pagenow'] && isset( $_GET['action'] ) && 'upload-theme' === $_GET['action']; // phpcs:ignore WordPress.Security.NonceVerification
	if ( ( $is_install && ! $is_upload ) || dox_uu_is_panel_request() ) {
		if ( ! wp_next_scheduled( 'dox_uu_purge' ) ) {
			wp_schedule_single_event( time() + 90, 'dox_uu_purge' );
		}
		return;
	}

	update_option( 'dox_uu_pending', array( 'time' => time(), 'attempts' => 0, 'installed' => false ), false );
	if ( ! wp_next_scheduled( 'dox_uu_finish' ) ) {
		wp_schedule_single_event( time() + 180, 'dox_uu_finish' );
	}
	// Al cerrar la petición y no aquí: un bulk upgrade puede tener más
	// actualizaciones por hacer en esta misma petición.
	dox_uu_fire_on_shutdown( 'install' );
}
add_action( 'upgrader_process_complete', 'dox_uu_after_upgrade', 20, 2 );

/**
 * Programa un paso del loopback para cuando termine esta petición, una sola vez
 * por paso. Antes devuelve la respuesta al visitante o al administrador para no
 * hacerle esperar.
 *
 * @param string $step 'install' o 'rebuild'.
 */
function dox_uu_fire_on_shutdown( $step ) {
	static $queued = array();
	if ( isset( $queued[ $step ] ) ) {
		return;
	}
	$queued[ $step ] = true;
	$inline          = doing_action( 'shutdown' ) || did_action( 'shutdown' );
	$run             = function () use ( $step, $inline ) {
		try {
			// Inline la petición externa aún no ha enviado su respuesta: no se corta.
			if ( ! $inline && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				if ( function_exists( 'litespeed_finish_request' ) ) {
					litespeed_finish_request();
				} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
			}
			dox_uu_loopback( $step );
		} catch ( \Throwable $e ) {
			// Un fallo aquí nunca debe romper la petición que actualizó el tema.
			unset( $e );
		}
	};
	// Modular en modo cron actualiza dentro de shutdown (prioridad 100) y luego
	// hace exit: un callback añadido ahora nunca llegaría a correr.
	if ( $inline ) {
		$run();
		return;
	}
	add_action( 'shutdown', $run, 99 );
}

/**
 * Crea un token de un solo uso para un paso. Se guarda solo su hash.
 *
 * @param string $step 'install' o 'rebuild'.
 * @return string Token en claro (solo viaja en el cuerpo del POST).
 */
function dox_uu_issue_token( $step ) {
	$token = wp_generate_password( 40, false );
	update_option(
		'dox_uu_loopback',
		array(
			'hash'    => hash( 'sha256', $token ),
			'step'    => $step,
			'expires' => time() + 600,
		),
		false
	);
	return $token;
}

/**
 * Comprueba y consume un token: paso correcto, sin caducar y con el hash igual.
 * La opción se borra antes de devolver true, así que solo sirve una vez.
 *
 * @param string $step  Paso pedido.
 * @param string $token Token recibido.
 * @return bool
 */
function dox_uu_verify_token( $step, $token ) {
	if ( ! is_string( $step ) || ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{40}$/', $token ) ) {
		return false;
	}
	dox_uu_forget_option( 'dox_uu_loopback' );
	$stored = get_option( 'dox_uu_loopback' );
	if ( ! is_array( $stored ) || empty( $stored['hash'] ) || empty( $stored['step'] ) || empty( $stored['expires'] ) ) {
		return false;
	}
	if ( $stored['step'] !== $step || time() > (int) $stored['expires'] ) {
		return false;
	}
	if ( ! hash_equals( (string) $stored['hash'], hash( 'sha256', $token ) ) ) {
		return false;
	}
	// Un solo uso: si otra petición se adelantó y ya la borró, esta no pasa.
	return (bool) delete_option( 'dox_uu_loopback' );
}

/**
 * IP local de esta web para saltarse Cloudflare, como hace Dox Care. Vacía si no
 * hay ninguna conocida (se envía con el DNS normal).
 *
 * @return string
 */
function dox_uu_loopback_ip() {
	$ip   = '';
	$addr = isset( $_SERVER['SERVER_ADDR'] ) && is_string( $_SERVER['SERVER_ADDR'] ) ? $_SERVER['SERVER_ADDR'] : '';
	if ( '' !== $addr && false !== filter_var( $addr, FILTER_VALIDATE_IP ) ) {
		$ip = $addr;
		// Se recuerda para cuando el loopback se lanza desde cron o consola.
		if ( get_option( 'dox_uu_server_addr' ) !== $ip ) {
			update_option( 'dox_uu_server_addr', $ip, false );
		}
	}
	foreach ( array( 'dox_uu_server_addr', 'dox_care_server_addr' ) as $option ) {
		if ( '' === $ip ) {
			$saved = get_option( $option );
			if ( is_string( $saved ) && false !== filter_var( $saved, FILTER_VALIDATE_IP ) ) {
				$ip = $saved;
			}
		}
	}
	$ip = apply_filters( 'dox_uu_loopback_ip', $ip );
	return ( is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : '';
}

/**
 * Lanza un paso de la cadena como petición POST a la propia web, con un token de
 * un solo uso en el cuerpo. Salta Cloudflare apuntando el DNS a la IP local solo
 * para esta petición. El parámetro NO se llama "action": WP Compress bloquea su
 * purga de Cloudflare cuando $_REQUEST['action'] no es suyo.
 *
 * @param string $step 'install' o 'rebuild'.
 * @return bool|null True si la web aceptó el paso (202 con la respuesta esperada),
 *                    false si falló y null si se agotó el tiempo (el paso
 *                    probablemente sigue corriendo: no hay que repetirlo).
 */
function dox_uu_loopback( $step ) {
	$added = false;
	try {
		$token = dox_uu_issue_token( $step );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$ip    = dox_uu_loopback_ip();
		$hook  = null;
		if ( '' !== $host && '' !== $ip ) {
			$hook = function ( $handle ) use ( $host, $ip ) {
				if ( defined( 'CURLOPT_RESOLVE' ) ) {
					$addr = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
					curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':443:' . $addr, $host . ':80:' . $addr ) );
				}
			};
			add_action( 'http_api_curl', $hook, 10, 3 );
			$added = true;
		}
		$response = wp_remote_post(
			home_url( '/' ),
			array(
				'timeout'    => 5,
				'redirection' => 0,
				'blocking'   => true,
				'sslverify'  => apply_filters( 'https_local_ssl_verify', false ),
				'headers'    => array( 'Cache-Control' => 'no-cache' ),
				'user-agent' => 'UiCore Updates/' . DOX_UU_VERSION . '; ' . home_url(),
				'body'       => array(
					'dox_uu_step'  => $step,
					'dox_uu_token' => $token,
				),
			)
		);
		if ( $added ) {
			remove_action( 'http_api_curl', $hook, 10 );
			$added = false;
		}
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			dox_uu_log( 'loopback ' . $step . ': ' . $message );
			// El receptor responde al instante, pero un servidor saturado puede
			// tardar más de 5 s en aceptar: el paso pudo arrancar igual.
			return ( false !== stripos( $message, 'timed out' ) || false !== strpos( $message, 'cURL error 28' ) ) ? null : false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$ok   = 202 === $code && 'dox-uu-accepted' === trim( (string) wp_remote_retrieve_body( $response ) );
		dox_uu_log( 'loopback ' . $step . ': ' . ( $ok ? 'accepted' : 'HTTP ' . $code ) );
		return $ok;
	} catch ( \Throwable $e ) {
		if ( $added && isset( $hook ) ) {
			remove_action( 'http_api_curl', $hook, 10 );
		}
		return false;
	}
}

/**
 * Responde 202 al loopback y suelta la conexión para seguir trabajando sin que
 * quien llamó espere.
 */
function dox_uu_respond_accepted() {
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	nocache_headers();
	status_header( 202 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	$body = 'dox-uu-accepted';
	header( 'Content-Length: ' . strlen( $body ) );
	header( 'Connection: close' );
	// Se descartan los buffers de otros plugins para que no añadan nada al cuerpo
	// y el Content-Length sea exacto.
	for ( $level = ob_get_level(); $level > 0; $level-- ) {
		if ( ! @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			break;
		}
	}
	echo $body; // phpcs:ignore WordPress.Security.EscapeOutput
	flush();
	if ( function_exists( 'litespeed_finish_request' ) ) {
		litespeed_finish_request();
	} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}
}

/**
 * Receptor del loopback. En una visita normal sale en la primera línea. Sin un
 * token válido (de un solo uso, sin caducar, comparado por hash) no hace nada.
 * Los datos van solo en el cuerpo del POST.
 */
function dox_uu_handle_loopback() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['dox_uu_step'], $_POST['dox_uu_token'] ) ) {
		return;
	}
	$step  = is_string( $_POST['dox_uu_step'] ) ? $_POST['dox_uu_step'] : '';
	$token = is_string( $_POST['dox_uu_token'] ) ? $_POST['dox_uu_token'] : '';
	if ( ! in_array( $step, array( 'install', 'rebuild' ), true ) || ! dox_uu_verify_token( $step, $token ) ) {
		status_header( 403 );
		exit;
	}
	define( 'DOX_UU_LOOPBACK', true );
	dox_uu_respond_accepted();
	// El trabajo va en wp_loaded para tener ya cargados todos los plugins y el
	// tema. El paso rebuild va tarde (99) para que Animate y Blocks hayan
	// registrado sus filtros de archivos.
	add_action(
		'wp_loaded',
		function () use ( $step ) {
			try {
				if ( 'install' === $step ) {
					dox_uu_step_install();
				} else {
					dox_uu_step_rebuild();
				}
			} catch ( \Throwable $e ) {
				dox_uu_log( 'step ' . $step . ' failed: ' . $e->getMessage() );
			}
			exit;
		},
		'install' === $step ? 10 : 99
	);
}
add_action( 'plugins_loaded', 'dox_uu_handle_loopback', PHP_INT_MAX );

/**
 * Paso install: instala los plugins del tema y, al terminar, lanza rebuild en
 * otra petición (con el framework nuevo cargado).
 */
function dox_uu_step_install() {
	$pending = dox_uu_get_pending();
	if ( ! $pending ) {
		dox_uu_log( 'install step without pending state' );
		return;
	}
	if ( empty( $pending['installed'] ) && 'locked' === dox_uu_install_bundled() ) {
		// Otra petición está instalando; el cron de respaldo vigila.
		return;
	}
	dox_uu_fire_on_shutdown( 'rebuild' );
}

/**
 * Paso rebuild: regenera CSS/JS con un framework ya nuevo y limpia. Si hay una
 * cadena pendiente la da por terminada; si no (revisión de 12 h) solo lo anota.
 */
function dox_uu_step_rebuild() {
	$pending = dox_uu_get_pending();
	if ( dox_uu_rebuild() ) {
		if ( $pending && ! empty( $pending['installed'] ) ) {
			dox_uu_complete( 'ok' );
		} elseif ( $pending ) {
			// Cadena sin instalar todavía: se reconstruye pero la cadena sigue abierta.
			dox_uu_log( 'rebuild done before install, chain left open' );
		} else {
			dox_uu_log( 'rebuild (health check) done' );
		}
	}
}

/**
 * Cierra la cadena y guarda el resultado.
 *
 * @param string $result 'ok' (loopback), 'fallback' (cron o panel) o 'gave up'.
 */
function dox_uu_complete( $result ) {
	delete_option( 'dox_uu_pending' );
	wp_clear_scheduled_hook( 'dox_uu_finish' );
	$settings_version = '';
	if ( class_exists( '\UiCore\Helper' ) && method_exists( '\UiCore\Helper', 'get_option' ) ) {
		$settings_version = (string) \UiCore\Helper::get_option( 'settings_version', '' );
	}
	dox_uu_record(
		array(
			'time'             => time(),
			'result'           => $result,
			'theme'            => wp_get_theme( get_template() )->get( 'Version' ),
			'framework'        => defined( 'UICORE_VERSION' ) ? (string) UICORE_VERSION : '',
			'settings_version' => $settings_version,
		)
	);
}

/**
 * Bloqueo atómico de la instalación: add_option falla si ya existe. Uno de más de
 * 10 minutos se da por muerto y se toma.
 *
 * @return bool True si se obtuvo el bloqueo.
 */
function dox_uu_acquire_lock() {
	global $wpdb;
	$name     = 'dox_uu_install_lock';
	$autoload = version_compare( (string) ( $GLOBALS['wp_version'] ?? '0' ), '6.6', '>=' ) ? 'off' : 'no';
	$now      = time();
	// INSERT IGNORE es atómico: solo una petición logra insertar la fila.
	$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, (string) $now, $autoload ) );
	dox_uu_forget_option( $name );
	if ( 1 === (int) $rows ) {
		return true;
	}
	$old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	if ( null === $old || $now - (int) $old < 10 * MINUTE_IN_SECONDS ) {
		return false;
	}
	// Bloqueo de más de 10 minutos: se da por muerto. El UPDATE condicionado al
	// valor viejo hace que solo una petición lo tome.
	$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, $name, (string) $old ) );
	dox_uu_forget_option( $name );
	return 1 === (int) $rows;
}

/**
 * Instala los plugins que vienen dentro del tema nuevo (el framework siempre).
 *
 * @return string 'done' o 'locked' si otra petición ya está instalando.
 */
function dox_uu_install_bundled() {
	if ( ! dox_uu_acquire_lock() ) {
		return 'locked';
	}
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	try {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$dir = get_template_directory() . '/inc/plugins/';
		if ( ! is_dir( $dir ) ) {
			dox_uu_log( 'missing ' . $dir );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			dox_uu_log( 'ZipArchive not available' );
		}
		foreach ( DOX_UU_BUNDLED as $path => $plugin ) {
			$zip = $dir . $plugin['slug'] . '.zip';
			if ( ! file_exists( $zip ) || ( $plugin['only_if_active'] && ! is_plugin_active( $path ) ) ) {
				continue;
			}
			// El paquete de rollback 2.4.1 de UiCore traía un uicore-framework.zip
			// roto; mejor no intentarlo que dejarlo a medias.
			$check = class_exists( 'ZipArchive' ) ? new ZipArchive() : null;
			if ( ! $check || true !== $check->open( $zip ) ) {
				dox_uu_log( $plugin['slug'] . ': invalid zip' );
				continue;
			}
			$check->close();
			$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
			$result   = $upgrader->install( $zip, array( 'overwrite_package' => true ) );
			dox_uu_log( $plugin['slug'] . ': ' . ( is_wp_error( $result ) ? $result->get_error_message() : ( $result ? 'ok' : 'failed' ) ) );
		}
		wp_clean_plugins_cache();

		$pending = dox_uu_get_pending();
		if ( $pending ) {
			$pending['installed'] = true;
			update_option( 'dox_uu_pending', $pending, false );
		}
	} catch ( \Throwable $e ) {
		dox_uu_log( 'install failed: ' . $e->getMessage() );
	} finally {
		delete_option( 'dox_uu_install_lock' );
	}
	return 'done';
}

/**
 * Regenera CSS y JS de UiCore (nueva settings_version) y limpia cachés. Solo con
 * el framework cargado.
 *
 * @return bool True si se regeneró.
 */
function dox_uu_rebuild() {
	if ( ! dox_uu_is_uicore_pro() || ! class_exists( '\UiCore\Settings' ) || ! method_exists( '\UiCore\Settings', 'clear_cache' ) ) {
		dox_uu_log( 'rebuild skipped: UiCore Settings not available' );
		return false;
	}
	try {
		\UiCore\Settings::clear_cache( true );
	} catch ( \Throwable $e ) {
		dox_uu_log( 'rebuild failed: ' . $e->getMessage() );
		return false;
	}
	dox_uu_cleanup();
	return true;
}

/**
 * Respaldo por cron (+180 s): si la cadena del loopback no terminó, la termina.
 * Cada camino es de un solo intento; tras 2 reintentos se rinde y no reprograma.
 */
function dox_uu_finish() {
	$pending = dox_uu_get_pending();
	if ( ! $pending ) {
		return;
	}
	if ( ! dox_uu_is_uicore_pro() ) {
		delete_option( 'dox_uu_pending' );
		return;
	}
	// Tope absoluto: pase lo que pase, a los 30 minutos se rinde.
	if ( time() - (int) $pending['time'] > 30 * MINUTE_IN_SECONDS ) {
		dox_uu_give_up();
		return;
	}
	$installed_before = ! empty( $pending['installed'] );

	if ( ! $installed_before ) {
		if ( 'locked' === dox_uu_install_bundled() ) {
			// Sigue instalando otra petición: no cuenta como intento.
			wp_schedule_single_event( time() + 180, 'dox_uu_finish' );
			return;
		}
		// Aquí el framework viejo sigue en memoria: reconstruir en esta petición
		// dejaría CSS/JS del framework antiguo. Se reconstruye en la siguiente.
		$pending = dox_uu_get_pending();
		if ( $pending ) {
			$pending['attempts'] = (int) $pending['attempts'] + 1;
			if ( $pending['attempts'] > 3 ) {
				dox_uu_give_up();
				return;
			}
			update_option( 'dox_uu_pending', $pending, false );
			wp_schedule_single_event( time() + 60, 'dox_uu_finish' );
		}
		return;
	}

	$pending['attempts'] = (int) $pending['attempts'] + 1;
	if ( $pending['attempts'] > 3 ) {
		dox_uu_give_up();
		return;
	}
	update_option( 'dox_uu_pending', $pending, false );

	$sent = dox_uu_loopback( 'rebuild' );
	if ( false === $sent ) {
		// Sin loopback: se reconstruye aquí, con el framework nuevo ya cargado
		// (esta petición empezó con la instalación hecha), seguro gracias a los
		// filtros de archivos y de https que van en cualquier contexto.
		if ( dox_uu_rebuild() ) {
			dox_uu_complete( 'fallback' );
			return;
		}
	}
	// Aceptado o sin respuesta a tiempo: el paso rebuild cierra la cadena; si no
	// lo hiciera, el cron la retoma (los intentos están acotados).
	wp_schedule_single_event( time() + 180, 'dox_uu_finish' );
}

/**
 * Da por fallida la cadena: no reprograma nada.
 */
function dox_uu_give_up() {
	delete_option( 'dox_uu_pending' );
	dox_uu_log( 'gave up' );
	dox_uu_record( array( 'time' => time(), 'result' => 'gave up' ) );
}
add_action( 'dox_uu_finish', 'dox_uu_finish' );

/**
 * Cron de una sola vez tras actualizar desde el panel de UiCore: ya terminó su
 * propio paso de plugins, solo faltan las cachés.
 */
function dox_uu_purge() {
	dox_uu_cleanup();
	dox_uu_record( array( 'time' => time(), 'result' => 'panel', 'theme' => wp_get_theme( get_template() )->get( 'Version' ) ) );
}
add_action( 'dox_uu_purge', 'dox_uu_purge' );

// Si el cron no llega a correr, lo termina la siguiente visita al panel de un
// administrador, pasados 2 minutos (antes el loopback sigue trabajando).
// admin_init también corre en admin-post.php sin sesión, así que sin la
// comprobación de permisos cualquiera podría lanzar la instalación.
add_action(
	'admin_init',
	function () {
		if ( ! get_option( 'dox_uu_pending' ) || wp_doing_ajax() || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$pending = dox_uu_get_pending();
		if ( $pending && time() - (int) $pending['time'] >= 120 ) {
			dox_uu_finish();
		}
	}
);

// ─── Archivos de UiCore Animate y UiCore Blocks ───────────────────────────────

/**
 * Carpeta de UiCore Animate si está activo y tiene sus archivos en disco; si no, ''.
 * Se usa la constante y no la clase del plugin: su clase Frontend solo carga en
 * peticiones del sitio, no en wp-admin ni en cron.
 *
 * @return string
 */
function dox_uu_animate_path() {
	if ( ! defined( 'UICORE_ANIMATE_PATH' ) || ! is_string( UICORE_ANIMATE_PATH ) || '' === UICORE_ANIMATE_PATH ) {
		return '';
	}
	$path = untrailingslashit( wp_normalize_path( UICORE_ANIMATE_PATH ) );
	return is_dir( $path . '/assets' ) ? $path : '';
}

/**
 * Añade a la lista los archivos que falten, comparando rutas normalizadas para
 * no duplicar lo que ya puso otro filtro.
 *
 * @param array $files  Lista de archivos de UiCore.
 * @param array $wanted Archivos que deberían estar.
 * @return array
 */
function dox_uu_merge_files( array $files, array $wanted ) {
	$present = array();
	foreach ( $files as $file ) {
		if ( is_string( $file ) ) {
			$present[ wp_normalize_path( $file ) ] = true;
		}
	}
	foreach ( $wanted as $file ) {
		$file = wp_normalize_path( $file );
		if ( ! isset( $present[ $file ] ) && file_exists( $file ) ) {
			$files[]          = $file;
			$present[ $file ] = true;
		}
	}
	return $files;
}

/**
 * Añade a los archivos globales de UiCore los de UiCore Animate, con las mismas
 * condiciones que usa Animate. Animate los añade con dos filtros que solo registra
 * en peticiones del sitio: si UiCore regenera uicore-global.js / .css desde wp-admin
 * o desde cron, quedan sin el script de entrada ni los keyframes y todo lo que lleva
 * uicore-animate-hide (opacity 0) se queda invisible. Aquí se añaden en cualquier
 * contexto, sin duplicar si el filtro de Animate ya los puso.
 *
 * @param mixed  $files    Lista de archivos globales de UiCore.
 * @param mixed  $settings Ajustes de UiCore (valores 'true' / 'false' en texto).
 * @param string $type     'css' o 'js'.
 * @return mixed
 */
function dox_uu_add_animate_files( $files, $settings, $type ) {
	$base = dox_uu_animate_path();
	if ( '' === $base || ! dox_uu_is_uicore_pro() || ! is_array( $files ) || ! is_array( $settings ) ) {
		return $files;
	}
	$wanted = array();
	if ( 'css' === $type ) {
		if ( 'true' === ( $settings['performance_animations'] ?? '' ) ) {
			$style = $settings['uianim_style'] ?? '';
			if ( is_array( $style ) ) {
				$style = $style['value'] ?? '';
			}
			// El nombre sale de los ajustes: solo letras, números, guion y guion bajo.
			$style    = ( is_string( $style ) && preg_match( '/^[A-Za-z0-9_-]+$/', $style ) ) ? $style : 'style1';
			$wanted[] = $base . '/assets/css/' . $style . '.css';
		}
	} elseif ( 'js' === $type ) {
		if ( 'true' === ( $settings['performance_animations'] ?? '' ) && 'true' === ( $settings['animations'] ?? '' ) && 'true' === ( $settings['uianim_scroll'] ?? '' ) ) {
			$wanted[] = $base . '/assets/js/scroll.js';
		}
		$wanted[] = $base . '/assets/js/entrance-animation.js';
	}
	return dox_uu_merge_files( $files, $wanted );
}
add_filter(
	'uicore_js_global_files',
	function ( $files, $settings = array() ) {
		return dox_uu_add_animate_files( $files, $settings, 'js' );
	},
	20,
	2
);
add_filter(
	'uicore_css_global_files',
	function ( $files, $settings = array() ) {
		return dox_uu_add_animate_files( $files, $settings, 'css' );
	},
	20,
	2
);

/**
 * Hoja de estilos de UiCore Blocks si está activo y existe en disco; si no, ''.
 *
 * @return string
 */
function dox_uu_blocks_css() {
	if ( ! defined( 'UICORE_BLOCKS_PATH' ) || ! is_string( UICORE_BLOCKS_PATH ) || '' === UICORE_BLOCKS_PATH ) {
		return '';
	}
	$file = untrailingslashit( wp_normalize_path( UICORE_BLOCKS_PATH ) ) . '/assets/css/frontend.css';
	return file_exists( $file ) ? $file : '';
}

/**
 * Añade el CSS de UiCore Blocks a la lista de archivos críticos (que con el ajuste
 * por defecto va dentro del CSS global). Blocks lo registra solo en peticiones del
 * sitio, igual que Animate, así que desde wp-admin o cron se perdía.
 *
 * @param mixed $files Lista de archivos.
 * @return mixed
 */
function dox_uu_add_blocks_files( $files ) {
	$css = dox_uu_blocks_css();
	if ( '' === $css || ! dox_uu_is_uicore_pro() || ! is_array( $files ) ) {
		return $files;
	}
	return dox_uu_merge_files( $files, array( $css ) );
}
add_filter(
	'uicore_css_global_critical_files',
	function ( $files ) {
		return dox_uu_add_blocks_files( $files );
	},
	20,
	2
);

// ─── Nunca http:// de esta web en el CSS de UiCore ────────────────────────────

/**
 * True si la dirección del sitio es https.
 *
 * @return bool
 */
function dox_uu_home_is_https() {
	return 'https' === wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME );
}

// UiCore arma la URL de la fuente de iconos con plugins_url(), que sigue el
// esquema de la petición actual: en cron, consola o un loopback sin HTTPS sale con
// http:// y el navegador la bloquea. UICORE_ASSETS es una constante, así que el
// único punto donde se puede corregir es este filtro.
add_filter(
	'uicore-icons-path',
	function ( $path ) {
		if ( is_string( $path ) && dox_uu_is_uicore_pro() && dox_uu_home_is_https() ) {
			return set_url_scheme( $path, 'https' );
		}
		return $path;
	}
);

/**
 * Cambia http://<este dominio> por https:// en el CSS. No toca otros dominios,
 * ni un puerto explícito, ni subdominios (http://www.w3.org, http://www.<dominio>
 * cuando el sitio es <dominio>).
 *
 * @param mixed $content Código CSS.
 * @return mixed
 */
function dox_uu_force_https_css( $content ) {
	if ( ! is_string( $content ) || '' === $content || ! dox_uu_is_uicore_pro() || ! dox_uu_home_is_https() ) {
		return $content;
	}
	$host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
	if ( '' === $host || false === stripos( $content, 'http://' . $host ) ) {
		return $content;
	}
	$fixed = preg_replace( '~http://(' . preg_quote( $host, '~' ) . ')(?![A-Za-z0-9_:-]|\.[A-Za-z0-9])~i', 'https://$1', $content );
	return is_string( $fixed ) ? $fixed : $content;
}
foreach ( array( 'uicore_css_global_code', 'uicore_css_global_critical_code' ) as $dox_uu_hook ) {
	add_filter(
		$dox_uu_hook,
		function ( $content ) {
			return dox_uu_force_https_css( $content );
		},
		20
	);
}
unset( $dox_uu_hook );

// ─── Limpieza y purga de cachés ───────────────────────────────────────────────

/**
 * Borra el zip que deja el botón Update de UiCore (queda público en uploads) y
 * vacía las cachés de página, de CSS y de Cloudflare. Cada paso va aislado: una
 * purga que falla nunca debe romper la actualización.
 */
function dox_uu_cleanup() {
	// Dentro del loopback la respuesta ya se envió: LiteSpeed Cache ya no puede
	// mandar su cabecera de purga y, con este filtro, deja la purga en cola para la
	// siguiente petición.
	if ( defined( 'DOX_UU_LOOPBACK' ) ) {
		add_filter( 'litespeed_delay_purge', '__return_true' );
	}
	try {
		dox_uu_delete_zip();
	} catch ( \Throwable $e ) {
		unset( $e );
	}

	// WP Compress: purga dura (render-flip). La suave, que es la de por defecto,
	// solo marca la caché como vieja y la sigue sirviendo.
	try {
		if ( class_exists( 'wps_ic_cache_integrations' ) && method_exists( 'wps_ic_cache_integrations', 'purgeAll' ) ) {
			$params = ( new ReflectionMethod( 'wps_ic_cache_integrations', 'purgeAll' ) )->getNumberOfParameters();
			if ( $params >= 7 ) {
				wps_ic_cache_integrations::purgeAll( false, true, false, true, true, false, 'render-flip' );
			} else {
				wps_ic_cache_integrations::purgeAll( false, true, false, true, true );
			}
		}
	} catch ( \Throwable $e ) {
		unset( $e );
	}

	// Cloudflare (HTML), como hace la propia actualización de WP Compress. Dentro de
	// wpc_purge_first_party porque WP Compress rechaza la purga si la petición trae
	// un parámetro "action" que no es suyo (admin-ajax de otros, update.php).
	try {
		if ( function_exists( 'wpc_purge_first_party' ) && class_exists( 'wps_ic_cache' ) && method_exists( 'wps_ic_cache', 'cfPurgeAllHtml' ) ) {
			wpc_purge_first_party(
				function () {
					return wps_ic_cache::cfPurgeAllHtml( true, true );
				}
			);
		}
	} catch ( \Throwable $e ) {
		unset( $e );
	}

	try {
		do_action( 'litespeed_purge_all' );
	} catch ( \Throwable $e ) {
		unset( $e );
	}
}

/**
 * Borra uicore-theme-update.zip de uploads, si está.
 */
function dox_uu_delete_zip() {
	$zip = wp_upload_dir()['basedir'] . '/uicore-theme-update.zip';
	if ( file_exists( $zip ) ) {
		wp_delete_file( $zip );
	}
}

// El zip también puede quedar si alguien actualiza desde el panel de UiCore.
add_action(
	'upgrader_process_complete',
	function () {
		try {
			dox_uu_delete_zip();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	},
	30
);

// ─── Revisión cada 12 horas (solo visitas al sitio) ───────────────────────────

/**
 * Cada 12 horas, en una visita normal (GET al sitio), mira si los archivos de
 * UiCore están sanos: sin http:// de este dominio, con el script de UiCore Animate
 * y con el CSS de UiCore Blocks. Si no, pide una reconstrucción por loopback al
 * cerrar la petición, así que el visitante no espera. Cada causa se corrige una
 * sola vez: si el archivo sigue mal, no se repite en bucle.
 */
function dox_uu_health_check() {
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || defined( 'DOX_UU_LOOPBACK' ) || is_admin() || wp_doing_cron() || wp_doing_ajax()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	if ( ! dox_uu_is_uicore_pro() || ! class_exists( '\UiCore\Settings' ) ) {
		return;
	}
	// Opción con autoload: leerla no cuesta una consulta extra por visita.
	if ( time() - (int) get_option( 'dox_uu_health_at' ) < 12 * HOUR_IN_SECONDS ) {
		return;
	}
	update_option( 'dox_uu_health_at', time(), true );
	// Con una cadena en marcha no se mete nadie más.
	if ( get_option( 'dox_uu_pending' ) ) {
		return;
	}

	$uploads = wp_upload_dir()['basedir'];
	$css     = $uploads . '/uicore-global.css';
	$js      = $uploads . '/uicore-global.js';
	$css_src = file_exists( $css ) ? (string) file_get_contents( $css ) : '';
	$js_src  = file_exists( $js ) ? (string) file_get_contents( $js ) : '';
	$causes  = array();

	// (a) http:// de este dominio, solo si el sitio es https.
	if ( '' !== $css_src && dox_uu_home_is_https() ) {
		$host        = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		$causes['http'] = '' !== $host && false !== stripos( $css_src, 'http://' . $host );
	}

	// (b) UiCore Animate: su script de entrada existe y lleva el marcador, pero el
	// JS global no. Si una versión futura lo renombra, no se regenera en falso.
	$animate = dox_uu_animate_path();
	$entry   = '' !== $animate ? $animate . '/assets/js/entrance-animation.js' : '';
	if ( '' !== $js_src && '' !== $entry && file_exists( $entry ) && false !== strpos( (string) file_get_contents( $entry ), 'data-ui-animation' ) ) {
		$causes['animate'] = false === strpos( $js_src, 'data-ui-animation' );
	}

	// (c) UiCore Blocks: un nombre de clase suyo, que sobrevive a la minificación,
	// debe estar en el CSS global. Con el CSS crítico en línea no está en el archivo.
	$blocks = dox_uu_blocks_css();
	if ( '' !== $css_src && '' !== $blocks && false !== strpos( (string) file_get_contents( $blocks ), 'uicore-bl-desktop-hidden' ) ) {
		$inline = class_exists( '\UiCore\Helper' ) && method_exists( '\UiCore\Helper', 'get_option' ) && 'true' === \UiCore\Helper::get_option( 'performance_inline_critical', 'false' );
		if ( ! $inline ) {
			$causes['blocks'] = false === strpos( $css_src, 'uicore-bl-desktop-hidden' );
		}
	}

	$marks = get_option( 'dox_uu_marks' );
	$marks = is_array( $marks ) ? $marks : array();
	$fire  = false;
	foreach ( $causes as $cause => $broken ) {
		if ( $broken && empty( $marks[ $cause ] ) ) {
			$marks[ $cause ] = time();
			$fire            = true;
		} elseif ( ! $broken && isset( $marks[ $cause ] ) ) {
			// Archivo sano otra vez: se libera la marca para poder arreglar un fallo futuro.
			unset( $marks[ $cause ] );
		}
	}
	update_option( 'dox_uu_marks', $marks, false );
	if ( $fire ) {
		dox_uu_fire_on_shutdown( 'rebuild' );
	}
}
add_action( 'wp_loaded', 'dox_uu_health_check', 100 );

// ─── Puesta al día al actualizar el plugin ────────────────────────────────────

/**
 * Una sola vez por versión: quita lo que dejaba 1.0.x. Si había una regeneración
 * pendiente (dox_uu_regenerate), se hace una vez por la vía nueva.
 */
function dox_uu_upgrade_routine() {
	// Opción con autoload: en el día a día no cuesta ninguna consulta.
	if ( get_option( 'dox_uu_db_version' ) === DOX_UU_VERSION ) {
		return;
	}
	update_option( 'dox_uu_db_version', DOX_UU_VERSION, true );
	delete_transient( 'dox_uu_lock' );
	delete_transient( 'dox_uu_css_checked' );
	delete_option( 'dox_uu_animate_rebuilt' );
	if ( false !== get_option( 'dox_uu_regenerate' ) ) {
		delete_option( 'dox_uu_regenerate' );
		if ( dox_uu_is_uicore_pro() && ! get_option( 'dox_uu_pending' ) ) {
			update_option( 'dox_uu_pending', array( 'time' => time(), 'attempts' => 0, 'installed' => true ), false );
			if ( ! wp_next_scheduled( 'dox_uu_finish' ) ) {
				wp_schedule_single_event( time() + 60, 'dox_uu_finish' );
			}
		}
	}
}
add_action( 'init', 'dox_uu_upgrade_routine' );

/**
 * Estado en la fila del plugin: versión publicada y última actualización.
 */
add_filter(
	'plugin_row_meta',
	function ( $meta, $file ) {
		if ( plugin_basename( DOX_UU_FILE ) !== $file ) {
			return $meta;
		}
		$theme = dox_uu_theme();
		if ( ! $theme ) {
			$meta[] = esc_html__( 'No UiCore theme connected to its license on this site.', 'uicore-updates' );
			return $meta;
		}
		$latest = dox_uu_latest_version();
		/* translators: 1: theme name, 2: installed version, 3: published version */
		$meta[] = esc_html( sprintf( __( '%1$s %2$s installed, %3$s published', 'uicore-updates' ), $theme->get( 'Name' ), $theme->get( 'Version' ), $latest ? $latest : '?' ) );
		$last = get_option( 'dox_uu_last' );
		if ( ! empty( $last['time'] ) ) {
			$labels = array(
				'ok'       => __( 'OK', 'uicore-updates' ),
				'panel'    => __( 'OK', 'uicore-updates' ),
				'fallback' => __( 'fallback', 'uicore-updates' ),
				'gave up'  => __( 'incomplete', 'uicore-updates' ),
			);
			$result = isset( $last['result'], $labels[ $last['result'] ] ) ? ' (' . $labels[ $last['result'] ] . ')' : '';
			/* translators: 1: date, 2: result in brackets or empty */
			$meta[] = esc_html( sprintf( __( 'Last update: %1$s%2$s', 'uicore-updates' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['time'] ), $result ) );
		}
		return $meta;
	},
	10,
	2
);

// ─── Plantillas de UiCore fuera de Google ─────────────────────────────────────
// Las plantillas del Theme Builder (cabeceras, pies, popups) y el kit de marca
// son tipos de post públicos, así que salen en el mapa del sitio y se pueden abrir
// sueltas. Se quedan abribles (el editor de Elementor las necesita), pero fuera
// del mapa y con noindex.
const DOX_UU_TEMPLATE_TYPES = array( 'uicore-tb', 'uicore-cd' );

// Mapa del sitio de WordPress.
add_filter(
	'wp_sitemaps_post_types',
	function ( $post_types ) {
		return array_diff_key( $post_types, array_flip( DOX_UU_TEMPLATE_TYPES ) );
	}
);

// Mapas de Yoast SEO y Rank Math.
$dox_uu_exclude_type = function ( $exclude, $post_type ) {
	return in_array( $post_type, DOX_UU_TEMPLATE_TYPES, true ) ? true : $exclude;
};
add_filter( 'wpseo_sitemap_exclude_post_type', $dox_uu_exclude_type, 10, 2 );
add_filter( 'rank_math/sitemap/exclude_post_type', $dox_uu_exclude_type, 10, 2 );

// noindex. Yoast junta su valor con este y deja el noindex; Rank Math quita los
// filtros de wp_robots, así que lleva el suyo.
add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( is_singular( DOX_UU_TEMPLATE_TYPES ) ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}
);
add_filter(
	'rank_math/frontend/robots',
	function ( $robots ) {
		if ( is_singular( DOX_UU_TEMPLATE_TYPES ) ) {
			$robots['index'] = 'noindex';
		}
		return $robots;
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'dox_uu_finish' );
		wp_clear_scheduled_hook( 'dox_uu_purge' );
		delete_site_transient( 'dox_uu_latest' );
		delete_option( 'dox_uu_loopback' );
		delete_option( 'dox_uu_install_lock' );
		delete_option( 'dox_uu_pending' );
	}
);
