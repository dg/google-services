<?php declare(strict_types=1);

namespace DG\Google;

use Google\Service\{Calendar, Gmail, Slides};


/**
 * Single source of truth for the OAuth scopes the MCP server requires. server.php authorizes with
 * the scopes of the enabled services; demo/bootstrap.php (the script the user runs to obtain the
 * token) requests the same, so the token it mints is guaranteed to cover everything the server needs.
 */
final class Scopes
{
	/**
	 * Scope needed by each service the MCP server exposes. Calendar uses the full read-write scope
	 * because calendar_create_event writes; which tools the model gets is decided by GOOGLE_TOOLS,
	 * so granting the scope does not by itself let the model change the calendar.
	 */
	public const Services = [
		'gmail' => Gmail::GMAIL_MODIFY,
		'calendar' => Calendar::CALENDAR,
		'slides' => Slides::PRESENTATIONS,
	];

	/**
	 * Scope a single tool needs beyond that of its service. The demo authorization requests it, but nothing
	 * requires it: a token without it keeps serving all other tools and only these ones fail.
	 */
	public const Optional = [
		'gmail_create_filter' => Gmail::GMAIL_SETTINGS_BASIC,
		'gmail_delete_filter' => Gmail::GMAIL_SETTINGS_BASIC,
	];


	/**
	 * @param  list<string>  $services
	 * @return list<string>
	 */
	public static function forServices(array $services): array
	{
		return array_values(array_intersect_key(self::Services, array_flip($services)));
	}


	/**
	 * @param  list<string>  $toolNames
	 * @return list<string>
	 */
	public static function optionalForTools(array $toolNames): array
	{
		return array_values(array_unique(array_intersect_key(self::Optional, array_flip($toolNames))));
	}
}
