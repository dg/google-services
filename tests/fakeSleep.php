<?php declare(strict_types=1);

// Replaces usleep() in the namespaces that wait for a rate limit; the pauses land in $GLOBALS['sleeps'].

namespace DG\Google\Gmail {
	function usleep(int $microseconds): void
	{
		$GLOBALS['sleeps'][] = $microseconds;
	}
}

namespace Google\Task {
	function usleep(int $microseconds): void
	{
		$GLOBALS['sleeps'][] = $microseconds;
	}
}
