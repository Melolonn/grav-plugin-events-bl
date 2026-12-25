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
namespace Events;

// import classes
require_once __DIR__.'/../vendor/autoload.php';

// tools to use
use Carbon\Carbon;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;

/**
 * Events Plugin Events Class
 *
 * The Events Class processes `event:` frontmatter and adds virtual Event pages
 * to the Grav page stack depending on **frequency** and **repeat** rules. Each
 * virtual page is assigned a new route using a static & unique 6 character
 * token based off the existing page id and date.
 *
 * PHP version 8.3+ (Grav 2.0)
 *
 * @category   Plugins
 * @package    Events
 * @author     Kaleb Heitzman <kalebheitzman@gmail.com>
 * @copyright  2016 Kaleb Heitzman
 * @license    https://opensource.org/licenses/MIT MIT
 * @version    1.1.0
 * @link       https://github.com/kalebheitzman/grav-plugin-events
 * @since      1.0.0 Initial Release
 */
class EventsProcessor
{
	/**
	 * @var  	object Grav Pages
	 * @since  	1.0.0 	Initial Release
	 */
	protected $pages;

	/**
	 * @var 	object Grav Taxonomy
	 * @since  	1.0.0 	Initial Release
	 */
	protected $taxonomy;

	/**
	 * @var 	array Event Categories
	 * @since  	1.0.16
	 */
	protected $eventCategories;

	/**
	 * Events Class Construct
	 *
	 * Setup a pointer to pages and taxonomy for processing cloned event pages
	 * into Grav.
	 *
	 * @since  1.0.0 Initial Release
	 * @return void
	 */
	public function __construct()
	{
		// get a grav instance
		$grav = \Grav\Common\Grav::instance();

		// we use pages and taxonomy to add cloned pages back into the flow
		$this->pages = $grav['pages'];
		$this->taxonomy = $grav['taxonomy'];

		// initialize eventCategories
		$this->eventCategories = [];
	}

	/**
	 * Process Event Pages
	 *
	 * This is where the Events plugin processes events into new dynamic pages.
	 * There are 3 processing steps for updating `$this->pages` before returning
	 * it for use in the main plugin Events class.
	 *
	 * ### STEP 1: Preprocess the Event
	 *
	 * This processes all Grav pages for `event:` frontmatter and runs appropriate
	 * filters for adding the page to `@taxonomy.type: event`.
	 *
	 * ### STEP 2: Process Repeating Events
	 *
	 * In this step, we process the page for the horizontal structure of events.
	 * This processes events with `event: repeat` frontmatter duplicating pages
	 * and updating dates based on `MTWRFSU` params.
	 *
	 * ### STEP 3: Process Reoccuring Events
	 *
	 * The final processing step looks at pages with `event: freq` frontmatter.
	 * This clones the event vertically on a calender using `daily, weekly,
	 * monthly, yearly` params.
	 *
	 * @since  1.0.15 Major Refactor
	 * @return object Grav Pages List
	 */
	public function all()
	{
		// get pages
		$pages = $this->pages;

		// get the events
		$collection = $pages->all();
		$collection->ofType('event');

		/**
		 * STEP 1: Preprocess the Event
		 *
		 * Preprocess the front matter for processing down the line
		 * this adds carbon _event frontmatter data for processing repeating
		 * dates and etc.
		 */
		$this->preprocessEventPages( $collection );

		/**
		 * STEP 2: Process Repeating Events
		 *
		 * Add repeating events to the collection via [MTWRFSU]
		 */
		$initial = $this->processRepeatingEvents( $collection );

		/**
		 * STEP 3: Process Reoccuring Events
		 *
		 * Add reoccuring events to the collection [daily, weekly, monthly, yearly].
		 */
		$reoccuring = $this->processReoccuringEvents( array_merge( $initial, $this->singleDayEvents( $collection ) ) );

		/**
		 * STEP 4: Add virtual events pages to Grav pages
		 */
		$initial = $this->addVirtualEventsPages( $initial );
		$reoccuring = $this->addVirtualEventsPages( $reoccuring );

		// give each repeated event the list of all its dates
		$this->storeAllDates( $collection, array_merge( $initial, $reoccuring ) );

		// merge the collection back into grav pages
		return $this->pages;
	}

	/**
	 * STEP 1: Preprocess Event Pages
	 *
	 * Preprocess the front matter for processing down the line
	 * this adds carbon `_event:` frontmatter data for processing repeating
	 * dates and etc.
	 *
	 * @param  object $collection Grav Collection
	 * @since  1.0.15 Major Refactor
	 * @return object $events Grav Collection
	 */
	private function preprocessEventPages( $collection )
	{
		foreach ( $collection as $page ) {

			// get header information
			$header = $page->header();
			if ( ! isset( $header->event['start'] ) ) {
				// skip this page only, the next ones still have to be processed
				continue;
			}

			// an unreadable date must not break the whole site: ignore it and log it
			foreach ( ['start', 'end', 'until', 'doors_open'] as $key ) {
				if ( isset( $header->event[$key] ) && ! $this->isReadableDate( $header->event[$key] ) ) {
					Grav::instance()['log']->warning( sprintf( 'plugin.events: unreadable date "%s: %s" in %s', $key, $header->event[$key], $page->filePath() ) );
					unset( $header->event[$key] );
				}
			}
			if ( ! isset( $header->event['start'] ) ) {
				continue;
			}

			// process date information
			$event = $header->event;

			// build a carbon events object to insert into header frontmatter
			$carbonEvent = [];
			$carbonEvent['start'] = Carbon::parse( $event['start'] );
			if ( isset( $event['end'] ) ) {
				$carbonEvent['end'] = Carbon::parse( $event['end'] );
			}

			// build an until date if needed
			if ( isset( $event['until'] ) ) {
				$carbonEvent['until'] = Carbon::parse( $event['until'] );
			}
			elseif ( isset( $event['freq'] ) && ! isset( $event['until'] ) ) {
				// get a Grav instance
				$grav = \Grav\Common\Grav::instance();

				$carbonEvent['until'] = Carbon::parse( $event['start'] )->addMonths( $grav['config']->get('plugins.events.display_months_out') );
				$header->event['until'] = Carbon::parse( $event['start'] )->addMonths( $grav['config']->get('plugins.events.display_months_out') )->format('m/d/Y g:ia');
			}

			//setup event status
			if( isset($event['status']) ) {
				$header->event['status'] = $event['status'];
			}

			// setup grav date
			$header->date = $header->event['start'];
			$page->date($header->date);

			// no line break between « » ! ? : ; and the word next to them
			$page->title( $this->nonBreakingSpaces( $page->title() ) );
			if ( isset( $event['subtitle'] ) ) {
				$header->event['subtitle'] = $this->nonBreakingSpaces( $event['subtitle'] );
			}

			// store the new carbon based dates in the header frontmatter
			$header->_event = $carbonEvent;

			// create new event taxonomy
			$eventTaxonomy = [];
			$eventTaxonomy['type'] = 'event';

			// get freq taxonomy
			if ( isset($event['freq']) ) {
				$eventTaxonomy['event_freq'] = $event['freq'];
			}

			// get repeat taxonomy
			if ( $this->repeatDays($event) ) {
				$eventTaxonomy['event_repeat'] = $this->repeatDays($event);
			}

			// get location taxonomy
			if ( isset($event['location']) ) {
				$eventTaxonomy['event_location'] = $event['location'];
			}

			// add taxonomies
			$taxonomy = $page->taxonomy();
			$newTaxonomy = array_merge($taxonomy, $eventTaxonomy);

			// add categories to $eventCategories
			if ( isset( $newTaxonomy['category'] ) ) {
				foreach ( $newTaxonomy['category'] as $category ) {
					if ( ! in_array($category, $this->eventCategories) ) {
						array_push($this->eventCategories, $category);
					}
				}
			}

			// set the page taxonomy
			$page->taxonomy($newTaxonomy);
			$header->taxonomy = $newTaxonomy;

			// add the page to the taxonomy map (for the events listing)
			$this->taxonomy->addTaxonomy($page, $newTaxonomy);
		}

		return $collection;
	}

	/**
	 * Days on which an event repeats, as a list of letters (MTWRFSU)
	 *
	 * The admin saves a list (`[M, W]`), but a string (`MW`) works as well.
	 *
	 * @param  array $event `event:` frontmatter
	 * @return array
	 */
	private function repeatDays( $event )
	{
		$repeat = $event['repeat'] ?? [];

		return is_array( $repeat ) ? array_values( array_filter( $repeat ) ) : str_split( trim( (string) $repeat ) );
	}

	/**
	 * French typography: make the spaces next to « » ! ? : ; non-breaking
	 *
	 * Only existing spaces are changed, and only for the display: the page file
	 * and the admin keep the text as it was typed.
	 *
	 * @param  mixed $text
	 * @since  1.2.0
	 * @return string
	 */
	private function nonBreakingSpaces( $text )
	{
		$text = (string) $text;

		// preg_replace() returns null on invalid UTF-8, the text is then kept
		return preg_replace( ['/(?<=[«‹]) +/u', '/ +(?=[»›!?:;])/u'], "\u{00A0}", $text ) ?? $text;
	}

	/**
	 * Can this frontmatter value be used as a date?
	 *
	 * @param  mixed $value
	 * @return bool
	 */
	private function isReadableDate( $value )
	{
		try {
			Carbon::parse( $value );
			return true;
		}
		catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * STEP 2: Process Repeating Events
	 *
	 * Search for `event: repeat:` frontmatter and add repeating events to the
	 * collection via [MTWRFSU].
	 *
	 * If `event: repeat:` frontmatter contains more than one letter, a whole
	 * week with this event is created. The full week is necessary for yearly
	 * events as the day of week would get messed up otherwise.
	 *
	 * @param  object $collection Grav collection
	 * @since  1.0.15 Major Refactor
	 * @return object Grav collection of the initial virtual pages
	 */
	private function processRepeatingEvents( $collection )
	{
		$pages = array();

		// carbon calc rules
		$carbonRules[Carbon::MONDAY   ] = 'M';
		$carbonRules[Carbon::TUESDAY  ] = 'T';
		$carbonRules[Carbon::WEDNESDAY] = 'W';
		$carbonRules[Carbon::THURSDAY ] = 'R';
		$carbonRules[Carbon::FRIDAY   ] = 'F';
		$carbonRules[Carbon::SATURDAY ] = 'S';
		$carbonRules[Carbon::SUNDAY   ] = 'U';

		// look for events with repeat rules
		foreach ( $collection as $page ) {
			$header = $page->header();

			if ( isset( $header->event['repeat'] ) && isset( $header->event['until'] ) ) {
				$rules = $this->repeatDays( $header->event );
				$until = Carbon::parse( $header->event['until'] );

				// multiple repeating events
				if ( count( $rules ) > 1 ) {
					for ( $i=0; $i<7; $i++) {
						$dates['start'] = $header->_event['start']->copy()->addDays($i);
						$dates['end'] = isset( $header->_event['end'] ) ? $header->_event['end']->copy()->addDays($i) : null;
						$rule = $carbonRules[$dates['start']->dayOfWeek];

						if ( $dates['start'] <= $until ) {
							// clone the page and add the new dates
							$clone = $this->clonePage( $page, $dates, $rule );
							if ( $clone ) {
								$pages[] = $clone;
							}
						}
					}
				}
			}
		}

		return $pages;
	}

	/**
	 * Events that reoccur (`freq`) without repeating on several days of the week
	 *
	 * processRepeatingEvents() only returns events with more than one letter in
	 * `repeat`, so the others have to be added for step 3.
	 *
	 * @param  object $collection Grav Collection
	 * @return array              Event pages
	 */
	private function singleDayEvents( $collection )
	{
		$pages = array();

		foreach ( $collection as $page ) {
			$event = $page->header()->event ?? [];
			if ( isset( $event['start'] ) && count( $this->repeatDays( $event ) ) <= 1 ) {
				$pages[] = $page;
			}
		}

		return $pages;
	}

	/**
	 * STEP 3: Process Reoccuring Events
	 *
	 * Search for `event: freq:` frontmatter and add pages vertically down
	 * the calendar to the collection. This processor will also look for
	 * `event: until:` frontmatter for determining when to stop processing the
	 * reoccuring event. If this front matter doesn't exist, then the plugin will
	 * look for a value set in the plugin config (+6 months) and process
	 * reoccuring event out to this date. If you need the event to reoccur further
	 * than this default then you must set an until date.
	 *
	 * @param  object $collection Grav collection
	 * @since  1.0.15 Major Refactor
	 * @return object Grav collection of the reoccuring virtual pages
	 */
	private function processReoccuringEvents( $collection )
	{
		$pages = array();

		foreach ( $collection as $page ) {
			$header = $page->header();

			if ( isset( $header->event['freq'] ) && isset( $header->event['until'] ) ) {
				// get some params to calculate
				$freq  = $header->event['freq'];
				$until = Carbon::parse( $header->event['until'] );
				$start = Carbon::parse( $header->event['start'] );
				$end   = isset( $header->event['end'] ) ? Carbon::parse( $header->event['end'] ) : null;

				// get the iteration count
				$count = $this->calculateCount( $freq, $until, $start );

				/**
				 * Calculate the New Dates based on the Count and Freq
				 */
				for ( $i=1; $i<=$count; $i++ ) {
					// get the new dates
					$dates = $this->calculateNewDates( $freq, $i, $start, $end );

					// get the new cloned event when the day matches
					$clone = $this->clonePage( $page, $dates );
					if ( $clone ) {
						$pages[] = $clone;
					}
				}
			}
		}

		return $pages;
	}

	/**
	 * STEP 4: Add virtual pages to Grav pages collection
	 *
	 * Add all previously generated virtual pages to Grav pages,
	 * except the following:
	 * - the virtual clone of the initial event
	 * - events that don't match the day of week
	 * - events on an exception date
	 *
	 * @param  object $pages Grav Collection of first pages to be added
	 * @return object         Grav Collection
	 */
	private function addVirtualEventsPages( $clones )
	{
		$pages = array();

		// carbon calc rules
		$carbonRules[Carbon::MONDAY   ] = 'M';
		$carbonRules[Carbon::TUESDAY  ] = 'T';
		$carbonRules[Carbon::WEDNESDAY] = 'W';
		$carbonRules[Carbon::THURSDAY ] = 'R';
		$carbonRules[Carbon::FRIDAY   ] = 'F';
		$carbonRules[Carbon::SATURDAY ] = 'S';
		$carbonRules[Carbon::SUNDAY   ] = 'U';

		foreach ( $clones as $clone ) {
			$header = $clone->header();
			$add = true;

			$start = Carbon::parse( $header->event['start'] );
			$_start = Carbon::parse( $header->_event['start'] );
			if ( $start == $_start ) {
				// don't add the virtual clone of the initial event
				$add = false;
			}

			$repeat = $this->repeatDays( $header->event );
			$dow = $carbonRules[$start->dayOfWeek];
			if ( $repeat && !in_array( $dow, $repeat ) ) {
				// don't add events that don't match the day of week
				$add = false;
			}

			// don't add events with exception dates. This is checked here and not in
			// clonePage(), otherwise an exception in the first week would also
			// remove this day from all the following weeks.
			foreach ( (array) ( $header->event['exceptions'] ?? [] ) as $exception ) {
				if ( ! empty( $exception['date'] ) && $this->isReadableDate( $exception['date'] )
					&& Carbon::parse( $exception['date'] )->isSameDay( $start ) ) {
					$add = false;
				}
			}

			if ( $add ) {
				// insert the page into grav pages
				$this->pages->addPage( $clone );
				$this->taxonomy->addTaxonomy( $clone, $clone->taxonomy() );
				$pages[] = $clone;
			}
		}

		return $pages;
	}

	/**
	 * Store all the dates of a repeated event in its real page
	 *
	 * The dates go in `_event: dates`, as text and in order, for the templates.
	 * An event that does not repeat gets nothing.
	 *
	 * @param  object $collection Grav Collection of the real event pages
	 * @param  array  $clones     Virtual pages that were added
	 * @since  1.2.0
	 * @return void
	 */
	private function storeAllDates( $collection, $clones )
	{
		$dates = array();
		foreach ( $clones as $clone ) {
			$header = $clone->header();
			$dates[$header->_event['source']][] = Carbon::parse( $header->event['start'] )->format('Y-m-d H:i:s');
		}

		foreach ( $collection as $page ) {
			$route = $page->route();
			if ( empty( $dates[$route] ) ) {
				continue;
			}

			$header = $page->header();
			$all = $dates[$route];
			$all[] = Carbon::parse( $header->event['start'] )->format('Y-m-d H:i:s');
			$all = array_unique( $all );
			sort( $all );
			$header->_event['dates'] = $all;
		}
	}

	/**
	 * Clone an Event Page
	 *
	 * This function clones a Grav Page and adds it as a virtual page to
	 * `$this->pages`. It also adds the page to `$this->taxonomy` so that we can
	 * query pages in templates and collection headers using `@taxonomy.event`.
	 * This will not create a physical page that is added to the filesystem.
	 *
	 * Adding a new page to the system happens by adding the new dates to the
	 * `event:` frontmatter, updating the `$page->date`, and adding a new and
	 * unique `$page->path` and `$page->route`.
	 *
	 * @param  object $page  Grav Page
	 * @param  array $dates  Carbon Dates
	 * @param  string $rule	 Rule for repeating events
	 * @since  1.0.1 Initial Release
	 * @return object        Grav Page
	 */
	private function clonePage( PageInterface $page, $dates, $rule = null )
	{
		// something went wrong in calculateNewDates, exit function
		if ( is_null($dates['start']) ) {
			return;
		}

		// clone the page
		$clone = clone $page;

		// get the clone header
		$header = clone $clone->header();

		// update the header dates
		$header->date = $dates['start']->format('m/d/Y g:i a');
		$header->event['start'] = $dates['start']->format('m/d/Y g:i a');
		if ( $dates['end'] ) {
			$header->event['end'] = $dates['end']->format('m/d/Y g:i a');
		}
		$clone->date($header->date);

		// set the media
		$media = $page->media();
		$clone->media($media);

		// Grav reads the text from the page folder, which a clone does not have
		$clone->rawMarkdown( $page->rawMarkdown() );

		// build a page token for lookup. It is based on the route and not on the
		// page id: Grav 2 gives clones a new random id on every request, so the
		// links to repeated events would never work.
		$token = substr( md5( $page->route() . $header->event['start'] ),0,6);
		$header->token = $token;

		// Grav 2 drops objects when a header is set, so keep the dates as text
		$header->_event = array_map( function ( $value ) {
			return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
		}, (array) $header->_event );

		// remember the real page, where the links of repeated events go. A clone
		// can itself be cloned, so an existing source is kept.
		if ( empty( $header->_event['source'] ) ) {
			$header->_event['source'] = $page->route();
		}

		// store a processing token for future repeating pages
		if ( ! is_null( $rule ) ) {
			$header->_event['rule'] = $rule;
			$header->_event['token'] = $token;
		}

		// build the path
		$path = $page->path() . '/' . $token;
		// build the route
		$route = $page->route() . '/' . $token;

		// check to see if this has been tokenized already and
		// clean it up.
		if ( is_null($rule) && isset($header->_event['rule']) ) {
			$path = str_replace('/' . $header->_event['token'], '', $path);
			$route = str_replace('/' . $header->_event['token'], '', $route);
		}

		// build a unique path
		$clone->path( $path );
		// build a unique route
		$clone->route( $route );
		// update the clone with the new header
		$clone->header( $header );
		// setting the header brings back the title as it was typed
		$clone->title( $page->title() );

		return $clone;
	}

	public function getEventCategories()
	{
		sort($this->eventCategories);
		return $this->eventCategories;
	}

	/**
	 * Recurring Count Calculator
	 *
	 * Calculate the recurring count for events
	 *
	 * @since  1.0.16
	 * @param  string $freq  Frequency to repeat
	 * @param  object $until Carbon DateTime
	 * @param  object $start Carbon DateTime
	 * @return integer       Repeat Count
	 */
	private function calculateCount( $freq, \Carbon\Carbon $until, \Carbon\Carbon $start )
	{
		/**
		 * Calculate the iteration count depending on frequency set
		 */
		
		$count = 0;

		// nothing to repeat if the end is before the start
		if ( $until < $start ) {
			return $count;
		}

		switch ( $freq ) {
			case 'daily':
				$count = (int) abs($until->diffInDays($start));
				break;

			case 'weekly':
				$count = (int) abs($until->diffInWeeks($start));
				break;

			case 'monthly':
				$count = (int) abs($until->diffInMonths($start));
				break;

			case 'yearly':
				$count = (int) abs($until->diffInYears($start));
				break;

			default:
				// 'none' or unknown: the event doesn't reoccur
				break;
		}

		return $count;
	}

	/**
	 * Calculate New Dates
	 *
	 * Calculates new dates based on the frequency and
	 * loop counter. Use Carbon DateTime to calculate the
	 * new dates.
	 *
	 * @param  string       $freq  Frequency
	 * @param  integery     $i     Loop Counter
	 * @param  CarbonCarbon $start DateTime
	 * @param  CarbonCarbon $end   DateTime
	 * @since  1.0.16
	 * @return array               New Dates
	 */
	private function calculateNewDates( $freq, $i, \Carbon\Carbon $start, ?\Carbon\Carbon $end )
	{
		// update the start and end dates of the event frontmatter
		switch ( $freq ) {
			case 'daily':
				$newStart = $start->copy()->addDays($i);
				$newEnd = $end?->copy()->addDays($i);
				break;

			case 'weekly':
				$newStart = $start->copy()->addWeeks($i);
				$newEnd = $end?->copy()->addWeeks($i);
				break;

			case 'monthly':
				$newStart = $start->copy()->addMonths($i);
				$newEnd = $end?->copy()->addMonths($i);
				break;

			case 'yearly':
				$newStart = $start->copy()->addYears($i);
				$newEnd = $end?->copy()->addYears($i);
				break;

			default:
				$newStart = null;
				$newEnd = null;
				break;
		}

		$newDates['start'] = $newStart;
		$newDates['end'] = $newEnd;

		return $newDates;
	}
}
