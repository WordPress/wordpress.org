import { useSyncExternalStore } from 'react';

/** Matches the phone breakpoint in try.css, below which the bar hides and the dialogs' buttons stack. */
const PHONE_QUERY = '(max-width: 600px)';

function subscribe( onChange: () => void ) {
	const query = window.matchMedia( PHONE_QUERY );
	query.addEventListener( 'change', onChange );
	return () => query.removeEventListener( 'change', onChange );
}

/** Whether the page is as narrow as a phone. */
export function useIsPhone() {
	return useSyncExternalStore(
		subscribe,
		() => window.matchMedia( PHONE_QUERY ).matches
	);
}
