<?php

/**
 * Seed The Events Calendar with rotating placeholder events.
 *
 * Creates events across a span of months (24 by default), cycling through the
 * templates below in order: A, B, C, A, B, C... Every event it creates is
 * tagged with a meta key, so `clean` removes exactly those and nothing else.
 *
 * Usage (run from the WordPress root, or add --path=/path/to/wp):
 *   wp eval-file seed-events.php                    Seed 24 months starting this month
 *   wp eval-file seed-events.php dry-run            Preview the schedule, save nothing
 *   wp eval-file seed-events.php seed 2026-11 24    Seed 24 months starting Nov 2026
 *   wp eval-file seed-events.php dry-run 2026-11 6  Preview 6 months starting Nov 2026
 *   wp eval-file seed-events.php clean              Delete every event this script created
 *
 * Uses The Events Calendar's ORM (tribe_events()->create()) rather than
 * `wp post create` + post meta, because TEC 6+ stores events in custom tables
 * that plain post meta writes don't populate, so those events never show up
 * in the calendar views.
 */

if (! defined('WP_CLI') || ! WP_CLI) {
	return;
}

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

// Events per month. 1 = strict rotation (one event a month: A, then B, then C).
// 3 = all three templates every month. Any number works; rotation carries over.
$per_month = 1;

// Meta key used to tag seeded events so `clean` only touches these.
$seed_key = '_tec_seed_event';

// Placeholder templates. "day" accepts a PHP relative weekday rule
// ("first monday", "second tuesday", "last friday") or a day number ("15").
// Day numbers past the end of a short month clamp to the last day.
$templates = [
	[
		'title'    => 'Bach: Complete Sonatas & Partitas',
		'excerpt'  => 'Aria Volenne performs all six of Bach\'s Sonatas and Partitas for solo violin in a single evening at Wigmore Hall.',
		'content'  => 'Bach wrote the six Sonatas and Partitas for solo violin (BWV 1001–1006) around 1720, during his years at Köthen, and they remain one of the summits of the violin repertoire. With nothing to accompany it, a single instrument carries melody, harmony and counterpoint at once. The cycle moves from the fugues of the sonatas to the dance movements of the partitas, and includes the Chaconne that closes the Partita No. 2 in D minor. Aria Volenne presents the complete cycle in one evening at Wigmore Hall, whose celebrated acoustic suits music this intimate and exposed. It is a rare chance to hear all six works together, as one journey through nearly everything a violin can express. Please note the early 6:00 pm start. The performance includes one intermission and runs approximately two hours.',
		'day'      => 'second tuesday',
		'time'     => '18:30',
		'duration' => 120, // minutes
	],
	[
		'title'    => 'Sibelius Violin Concerto',
		'excerpt'  => 'Short summary for the Sibelius Violin Concerto.',
		'content'  => 'Sibelius once hoped to become a concert violinist, and that ambition shows throughout his only concerto. The Concerto in D minor, Op. 47 premiered in 1904 and was revised the following year. The solo violin enters over a hush of muted strings. The slow movement is among the most heartfelt in the repertoire, and the driving finale was famously described by the critic Donald Tovey as "a polonaise for polar bears." Aria Volenne performs the concerto with The Centennial Symphony Orchestra under the baton of Marta Lindqvist in Boston\'s historic Symphony Hall, renowned worldwide for its exceptional acoustics. The program also includes works by Mozart and Vivaldi.',
		'day'      => 'third saturday',
		'time'     => '10:00',
		'duration' => 180,
	],
	[
		'title'    => 'Lunchtime Webinar (Placeholder)',
		'excerpt'  => 'Short summary for the lunchtime webinar.',
		'content'  => 'Longer description for the lunchtime webinar. Replace with real copy.',
		'day'      => 'last thursday',
		'time'     => '12:00',
		'duration' => 60,
	],
];

// ---------------------------------------------------------------------------
// Script
// ---------------------------------------------------------------------------

if (! function_exists('tribe_events')) {
	WP_CLI::error('The Events Calendar does not appear to be active on this site.');
}

$mode   = $args[0] ?? 'seed';
$start  = $args[1] ?? wp_date('Y-m');
$months = isset($args[2]) ? (int) $args[2] : 24;

if (! in_array($mode, ['seed', 'dry-run', 'clean'], true)) {
	WP_CLI::error("Unknown mode '{$mode}'. Use seed, dry-run or clean.");
}

global $wpdb;

// Find previously seeded events with a direct query, so TEC's own query
// filters (which hide past events, etc.) can't make us miss any.
$existing = array_map(
	'intval',
	$wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			 WHERE p.post_type = %s AND m.meta_key = %s",
			'tribe_events',
			$seed_key
		)
	)
);

// --- clean -----------------------------------------------------------------
if ('clean' === $mode) {
	if (! $existing) {
		WP_CLI::success('No seeded events found. Nothing to delete.');
		return;
	}

	WP_CLI::confirm(sprintf('Permanently delete %d seeded events?', count($existing)));

	foreach ($existing as $id) {
		wp_delete_post($id, true);
	}

	WP_CLI::success(sprintf('Deleted %d seeded events.', count($existing)));
	return;
}

// --- seed / dry-run --------------------------------------------------------
$tz      = wp_timezone();
$tz_name = wp_timezone_string();
$first   = DateTimeImmutable::createFromFormat('!Y-m', $start, $tz);

if (! $first || $first->format('Y-m') !== $start) {
	WP_CLI::error("Start month must be in YYYY-MM format, got '{$start}'.");
}
if ($months < 1) {
	WP_CLI::error('Number of months must be at least 1.');
}

if ($existing) {
	if ('seed' === $mode) {
		WP_CLI::confirm(sprintf('%d seeded events already exist. Create another set anyway?', count($existing)));
	} else {
		WP_CLI::log(sprintf('Note: %d seeded events already exist on this site.', count($existing)));
	}
}

// Turn a template's day rule + time into a concrete start datetime for a month.
$resolve_start = function ($rule, $time, DateTimeImmutable $month) use ($tz) {
	if (is_numeric($rule)) {
		$day  = min(max(1, (int) $rule), (int) $month->format('t'));
		$date = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day);
	} else {
		// e.g. "second tuesday of November 2026"
		$date = new DateTimeImmutable($rule . ' of ' . $month->format('F Y'), $tz);
	}

	[$hour, $minute] = array_map('intval', explode(':', $time));

	return $date->setTime($hour, $minute);
};

$rows    = [];
$created = 0;
$i       = 0;

for ($m = 0; $m < $months; $m++) {
	$month = $first->modify("+{$m} months");

	for ($n = 0; $n < $per_month; $n++, $i++) {
		$tpl = $templates[$i % count($templates)];

		try {
			$starts = $resolve_start($tpl['day'], $tpl['time'], $month);
		} catch (Exception $e) {
			WP_CLI::error("Could not understand day rule '{$tpl['day']}' for '{$tpl['title']}'.");
		}

		$ends = $starts->modify('+' . (int) $tpl['duration'] . ' minutes');

		$row = [
			'ID'    => '-',
			'start' => $starts->format('Y-m-d H:i'),
			'end'   => $ends->format('Y-m-d H:i'),
			'title' => $tpl['title'],
		];

		if ('seed' === $mode) {
			$event = tribe_events()
				->set_args(
					[
						'title'      => $tpl['title'],
						'excerpt'    => $tpl['excerpt'],
						'content'    => $tpl['content'],
						'status'     => 'publish',
						'start_date' => $starts->format('Y-m-d H:i:s'),
						'end_date'   => $ends->format('Y-m-d H:i:s'),
						'timezone'   => $tz_name,
					]
				)
				->create();

			if (! $event instanceof WP_Post) {
				WP_CLI::warning("Failed to create '{$tpl['title']}' on {$row['start']}.");
				continue;
			}

			update_post_meta($event->ID, $seed_key, 1);

			if (! empty($tpl['category'])) {
				wp_set_object_terms($event->ID, $tpl['category'], 'tribe_events_cat');
			}

			$row['ID'] = $event->ID;
			$created++;
		}

		$rows[] = $row;
	}
}

WP_CLI\Utils\format_items('table', $rows, ['ID', 'start', 'end', 'title']);

$last = $first->modify('+' . ($months - 1) . ' months');

if ('dry-run' === $mode) {
	WP_CLI::success(
		sprintf('Dry run: %d events would be created (%s to %s). Nothing was saved.', count($rows), $first->format('M Y'), $last->format('M Y'))
	);
} else {
	WP_CLI::success(
		sprintf('Created %d events (%s to %s). Remove them any time with: wp eval-file seed-events.php clean', $created, $first->format('M Y'), $last->format('M Y'))
	);
}
