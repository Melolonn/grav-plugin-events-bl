<?php
/**
 *     __                         __
 *    / /_  _________ _____  ____/ /_____________
 *   / __ \/ ___/ __ `/ __ \/ __  / ___/ ___/ __ \
 *  / /_/ / /  / /_/ / / / / /_/ / /  / /__/ /_/ /
 * /_.___/_/   \__,_/_/ /_/\__,_/_/   \___/\____/
 *
 * Designed + Developed
 * by Kaleb Heitzman
 * https://brandr.co
 *
 * (c) 2016
 */
namespace Grav\Plugin;

// import classes
require_once __DIR__.'/vendor/autoload.php';
require_once __DIR__.'/classes/iCalendarProcessor.php';
require_once __DIR__.'/classes/calendarProcessor.php';
require_once __DIR__.'/classes/eventsProcessor.php';

use Grav\Common\Data\Blueprint;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Plugin;
use Grav\Common\Grav;
use RocketTheme\Toolbox\Event\Event;

use Carbon\Carbon;

/**
 * Grav Events
 *
 * The Events Plugin provides Event Listings and Calendars for your Grav
 * powered website. This plugin searches each page for `event:` frontmatter
 * and then sets a custom taxonomy named *type* to *event*. It also sets
 * a repeating and frequency taxonomy to build more intricate collections.
 * The `event_repeat` taxonomy will take a string in the format `MTWRFSU` and
 * the `event_freq` taxonomy will take `daily, weekly, monthly, or yearly`.
 * These taxonomies are automatically added and processed by the plugin.
 *
 * Below is a sample of what an `event:` front matter section would look like in
 * a Grav page. Note: You can used the event template and yaml included in the
 * plugin for use in the admin plugin or add `event:` frontmatter to any page of
 * your choice. This plugin is smart enough to add any page to `@taxonomy.type`
 * as an event so you can build collections off of pages taxonomized with the
 * __event__ taxonomy type.
 *
 * ```
 * event:
 *     start: 01/01/2015 6:00pm
 *     end: 01/01/2015 7:00pm
 *     repeat: MTWRFSU
 *     freq: weekly
 *     until: 01/01/2020
 *     location: Raleigh, NC
 *     coordinates: 14 East Peace Street, Raleigh
 * ```
 *
 * PHP version 8.3+ (Grav 2.0)
 *
 * @package    Events
 * @author     Kaleb Heitzman <kalebheitzman@gmail.com>
 * @copyright  2016 Kaleb Heitzman
 * @license    https://opensource.org/licenses/MIT MIT
 * @version    1.2.0
 * @link       https://github.com/kalebheitzman/grav-plugin-events
 * @since      1.0.0 Initial Release
 */
class EventsPlugin extends Plugin
{
	/**
	 * Current Carbon DateTime
	 *
	 * @since  1.0.0 Initial Release
	 * @var    object Carbon DateTime
	 */
	protected $now;

	/**
	 * Events/Events Class
	 *
	 * Processes pages for `event:` frontmatter and then inserts repeating and
	 * reoccuring events into Grav Pages with updated dates, route, and path.
	 *
	 * @since  1.0.0 Initial Release
	 * @var    object Events
	 */
	protected $events;

	/**
	 * Events/Calendar Class
	 *
	 * Provides data to be used in the `calendar.html.twig` template.
	 *
	 * @since  1.0.0 Initial Release
	 * @var    object Calendar
	 */
	protected $calendar;

	/**
	 * Get Subscribed Events
	 *
	 * @since  1.0.0 Initial Release
	 * @return array
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onPluginsInitialized' => ['onPluginsInitialized', 0],
			'onGetPageTemplates'   => ['onGetPageTemplates', 0],
			// Subscribed unconditionally on purpose (Grav 2.0): Admin 2.0 saves
			// through the API plugin, where isAdmin() is still false while
			// plugins initialize. The event only fires during admin/API writes.
			'onAdminSave'          => ['onAdminSave', 0],
			// same reason: the list of templates is built during an API request
			'onAdminPageTypes'     => ['onAdminPageTypes', 0],
			'onApiBeforePageUpdate' => ['onApiBeforePageUpdate', 0],
		];
	}

	/**
	 * Is the current request an admin or API (Admin 2.0) request?
	 *
	 * isAdmin() alone is not enough on Grav 2.0: the API plugin only sets up
	 * the admin context when it dispatches a route, which is after plugins have
	 * been initialized. So the request path is checked as well.
	 *
	 * @since  1.2.0 Grav 2.0 support
	 * @return bool
	 */
	protected function isBackendRequest(): bool
	{
		if ( $this->isAdmin() ) {
			return true;
		}

		$path = '/' . trim((string) $this->grav['uri']->path(), '/');
		$routes = ['/api', (string) $this->config->get('plugins.api.route')];

		foreach ( $routes as $route ) {
			$route = trim($route, '/');
			if ( $route === '' ) {
				continue;
			}
			$route = '/' . $route;
			if ( $path === $route || strpos($path, $route . '/') === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Initialize plugin configuration
	 *
	 * Determine if the plugin should run and set the custom
	 * taxonomies to store event information in. We also initialize the Events
	 * and Calendar class that this plugin utilizes and then we start
	 * intercepting Grav hooks to build our events list and insert any vars
	 * we need into the system.
	 *
	 * @since  1.0.0 Initial Release
	 * @return void
	 */
	public function onPluginsInitialized()
	{
		// Nothing else is needed for admin/API requests so close it out
		// (onAdminSave is already subscribed in getSubscribedEvents())
		if ( $this->isBackendRequest() ) {
			// allow the event form to call them
			Blueprint::addAllowedDynamicCallable(self::class . '::places');
			Blueprint::addAllowedDynamicCallable(self::class . '::organizers');
			return;
		}

		// Add these to taxonomy for events management
		$event_taxonomies = array('type', 'event_freq', 'event_repeat', 'event_location');
		$taxonomy_config = array_merge((array)$this->config->get('site.taxonomies'), $event_taxonomies);
		$this->config->set('site.taxonomies', $taxonomy_config);

		// get the current datetime with c
		$this->now = Carbon::now();

		// set the calendar accessor
		$this->calendar = new \Events\CalendarProcessor();

		// set the events accessor
		$this->events = new \Events\EventsProcessor();

		// enable the following hooks
		$this->enable([
			'onTwigTemplatePaths' => ['onTwigTemplatePaths', 0],
			'onPagesInitialized' => ['onPagesInitialized', 0],
			'onTwigInitialized' => ['onTwigInitialized', 0],
			'onTwigSiteVariables' => ['onTwigSiteVariables', 0],
		]);
	}

	/**
	 * Keep the site's words in its own language when languages are off
	 *
	 * A site in one language does not need Grav's multi-language mode, but
	 * without it Grav always translates in English. When `languages.supported`
	 * is empty and `languages.default_lang` is set (e.g. `fr`), the words of
	 * that language replace the English ones. English stays as a fallback for
	 * the words that are not translated.
	 *
	 * @since  1.2.0
	 * @return void
	 */
	public function onTwigInitialized()
	{
		$lang = (string) $this->config->get('system.languages.default_lang');

		if ( $lang === '' || $lang === 'en' || $this->grav['language']->enabled() ) {
			return;
		}

		$languages = $this->grav['languages'];
		$words = $languages->get($lang);

		if ( is_array($words) ) {
			$languages->set('en', array_replace_recursive((array) $languages->get('en'), $words));
		}
	}

	/**
	 * Add current directory to twig lookup paths.
	 *
	 * Add the templates directory to the twig directory look up path so we
	 * can load our page templates. These are overridable by the theme and
	 * are only meant as a starting point.
	 *
	 * @since  1.0.0 Initial Release
	 * @return void
	 */
	public function onTwigTemplatePaths()
	{
		// add templates to twig path
		$this->grav['twig']->twig_paths[] = __DIR__ . '/templates';
	}

	/**
	 * Add repeating and reoccuring events as Grav pages
	 *
	 * Repeating Events: events the tile horizontally in a week `MTWRFSU`
	 * Reoccuring Events: events that tile vertically through `daily, weekly,
	 * monthly, yearly`
	 *
	 * The Events/Events class searches for pages with `event:` frontmatter and
	 * processes these into new Grav pages as needed. This is a dynamic operation
	 * and does not add new physical pages to the filesystem.
	 *
	 * @since  1.0.0 Initial Release
	 * @return void
	 */
	public function onPagesInitialized()
	{
		// get instances of all events
		$this->events->all();
	}

	/**
	 * Association with page templates
	 *
	 * @param  Event $event
	 * @since  1.0.15 Major Refactor
	 * @return void
	 */
	public function onGetPageTemplates(Event $event)
	{
		$types = $event->types;

		/* @var Locator $locator */
		$locator = Grav::instance()['locator'];

		// Set blueprints & templates.
		$types->scanBlueprints($locator->findResource('plugin://events/blueprints'));
		$types->scanTemplates($locator->findResource('plugin://events/templates'));

		// reverse the FUBARd order of blueprints
		$event = array_reverse($types['event']);
		$types['event'] = $event;
	}

	/**
	 * Set needed variables to display events
	 *
	 * For the calendar page, we load the appropriate js and css to make the
	 * calendar work smoothly as well as add the appropriate calendar twig
	 * variables.
	 *
	 * @since  1.0.0 Initial Release
	 * @return void
	 */
	public function onTwigSiteVariables()
	{
		// setup
		$page = 			$this->grav['page'];
		$pages = 			$this->grav['pages'];
		$collection = 		$pages->all()->ofType('event')->published(); // no drafts
		$twig = 			$this->grav['twig'];
		$assets = 			$this->grav['assets'];

		/** @var Uri $uri */
		$uri = 				$this->grav['uri'];
		$type = 			$uri->extension();

		// only load the vars if calendar page
		if ($page->template() == 'calendar')
		{
			$yearParam = $this->grav['uri']->param('year');
			$monthParam = $this->grav['uri']->param('month');

			$twigVars = $this->calendar->twigVars($yearParam, $monthParam);
			$calVars = $this->calendar->calendarVars($collection);

			// add calendar to twig as calendar
			$twigVars['calendar']['events'] = $calVars;
			$twig->twig_vars['calendar'] = array_shift($twigVars);

			if ( $type == 'json' ) {
				// pages can't be encoded to JSON, so turn them into arrays
				array_walk_recursive($calVars, function (&$item) {
					$item = $this->eventToArray($item);
				});
				$twig->twig_vars['calendarJson'] = $calVars;
			}
		}

		// output on events
		if ( $page->template() == 'events' && $type == 'json' ) {
			$events = [];
			foreach($collection as $eventPage) {
				$events[] = $this->eventToArray($eventPage);
			}
			$twig->twig_vars['eventsJson'] = $events;
		}

		$twig->twig_vars['eventCategories'] = $this->events->getEventCategories();

		// scripts
		$js = 'plugin://events/assets/events.min.js';
		$assets->add('jquery');
		$assets->addJs($js, 1);

		// styles
		$css = 'plugin://events/assets/events.min.css';
		$assets->addCss($css);
	}

	/**
	 * Event page as an array, for the JSON output
	 *
	 * @param  PageInterface $page
	 * @return array
	 */
	protected function eventToArray(PageInterface $page): array
	{
		$header = (array) $page->header();
		unset($header['_event']); // internal data of the plugin

		return [
			'id'        => $page->id(),
			'title'     => $page->title(),
			'date'      => $page->date(),
			'header'    => $header,
			'content'   => $page->content(),
			'summary'   => $page->summary(),
			'lang'      => $page->language(),
			'meta'      => $page->contentMeta(),
			'slug'      => $page->slug(),
			'permalink' => $page->permalink(),
		];
	}

	/**
	 * Places already used by the events, for the form in the admin
	 *
	 * @since  1.2.0
	 * @return array Place name => address
	 */
	public static function places(): array
	{
		return self::alreadyUsed( function ( array $event ) {
			$address = trim( (string) ( $event['coordinates'] ?? '' ) );
			// old events may have GPS coordinates here, which are not shown
			$address = preg_match( '/^[-0-9., ]+$/', $address ) ? '' : $address;

			return [ (string) ( $event['location'] ?? '' ) => $address ];
		} );
	}

	/**
	 * Organizers already used by the events, for the form in the admin
	 *
	 * @since  1.2.0
	 * @return array Organizer name => link
	 */
	public static function organizers(): array
	{
		return self::alreadyUsed( function ( array $event ) {
			// « # » means no link, as in the templates
			return array_map(
				fn( $link ) => trim( (string) $link ) === '#' ? '' : trim( (string) $link ),
				array_filter( (array) ( $event['organizers'] ?? [] ), fn( $link ) => ! is_array( $link ) )
			);
		} );
	}

	/**
	 * Names already used by the events, with their detail (address or link)
	 *
	 * There is no list to maintain: a new name typed in an event is offered in
	 * the next ones. The names of the events saved last come first. When a name
	 * has several details, the one saved last is used.
	 *
	 * @param  callable $read Gives the name => detail pairs of an event
	 * @since  1.2.0
	 * @return array Name => detail
	 */
	protected static function alreadyUsed( callable $read ): array
	{
		$pages = Grav::instance()['pages'];
		$pages->enablePages();

		$events = [];
		foreach ( $pages->all()->ofType('event') as $page ) {
			$event = (array) ( $page->header()->event ?? [] );
			// the date of the event decides between pages saved together (copy of the site)
			$order = [ (int) $page->modified(), (int) strtotime( (string) ( $event['start'] ?? '' ) ) ];
			$events[] = [ 'order' => $order, 'event' => $event ];
		}
		usort( $events, fn( $a, $b ) => $b['order'] <=> $a['order'] );

		$used = [];
		foreach ( $events as $item ) {
			foreach ( $read( $item['event'] ) as $name => $detail ) {
				$name = trim( (string) $name );
				if ( $name === '' ) {
					continue;
				}
				// « SCOPS » and « Scops » are the same
				$key = str_replace( '’', "'", mb_strtolower( $name ) );
				$used[$key] ??= [ 'name' => $name, 'detail' => $detail ];
				// the event saved last may have no detail
				$used[$key]['detail'] = $used[$key]['detail'] ?: $detail;
			}
		}

		return array_column( $used, 'detail', 'name' );
	}

	/**
	 * French names for the page templates in the admin
	 *
	 * Grav names them after their file (`events.html.twig` gives « Events »).
	 * The templates used on this site come first, then the others. A template
	 * that is not in this list keeps its name.
	 *
	 * @param  Event $event
	 * @since  1.2.0
	 * @return void
	 */
	public function onAdminPageTypes(Event $event)
	{
		$names = [
			'default'      => 'Page simple',
			'event'        => 'Événement',
			'events'       => "Liste d'événements",
			'calendar'     => 'Calendrier',
			'blog'         => 'Blog (liste d\'articles)',
			'item'         => 'Article de blog',
			'modular'      => 'Page en blocs (modulaire)',
			'form'         => 'Formulaire',
			'external'     => 'Lien externe',
			'error'        => "Page d'erreur",
		];
		// never useful here. Remove a name from this list to get it back.
		$hidden = ['comments', 'flex-objects', 'root'];

		$types = array_diff_key( (array) $event['types'], array_flip( $hidden ) );

		// only the templates that exist, in the order of $names, then the others
		$event['types'] = array_intersect_key( $names, $types ) + $types;
	}

	/**
	 * Save the organizers in the order chosen in the form
	 *
	 * The API merges the new values into the saved page, which keeps the old
	 * order. The form always sends all the organizers, so the old list can be
	 * removed first.
	 *
	 * @param  Event $event
	 * @since  1.2.0
	 * @return void
	 */
	public function onApiBeforePageUpdate(Event $event)
	{
		$page = $event['page'];

		if ( is_array( $event['data']['header']['event']['organizers'] ?? null ) ) {
			$saved = (array) ( $page->header()->event ?? [] );
			unset( $saved['organizers'] );
			$page->modifyHeader( 'event', $saved );
		}
	}

	/**
	 * Process Event Information
	 *
	 * Fires before an object is saved by the classic admin or, on Grav 2.0,
	 * by the API plugin (Admin 2.0). For the plugin settings it triggers the
	 * iCalendar import. Nothing is done for pages.
	 *
	 * @param  Event $event
	 * @since  1.0.15 Location Field Update
	 * @since  1.2.0  Grav 2.0 support
	 * @return void
	 */
	public function onAdminSave(Event $event)
	{
		$obj = $event['object'] ?? null;

		// pages have nothing to process, only the plugin settings do
		if ( ! $obj instanceof PageInterface ) {
			$this->handleSettingsSave($obj);
		}
	}

	/**
	 * Handle saving of the plugin settings
	 *
	 * Starts the iCalendar import when requested and resets the flag.
	 *
	 * @param  mixed $obj The object that is being saved
	 * @since  1.2.0 Grav 2.0 support (extracted from onAdminSave)
	 * @return void
	 */
	protected function handleSettingsSave($obj)
	{
		// onAdminSave also fires for users, other plugins' settings, etc.
		if ( ! ($obj instanceof \ArrayAccess) || ! isset($obj['icalendar_update']) ) {
			return;
		}

		$update_mode = (int) $obj['icalendar_update'];

		if ( $update_mode != 0 ) {
			// process iCalendar file(s)
			$icalendar = new \Events\iCalendarProcessor();
			$icalendar->process($update_mode-1);

			// reset flag
			$obj['icalendar_update'] = 0;
		}
	}
}
