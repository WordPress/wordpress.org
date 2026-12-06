import {
	useEffect,
	useId,
	useRef,
	useState,
	type KeyboardEvent as ReactKeyboardEvent,
	type RefObject,
} from 'react';
import { __ } from '@wordpress/i18n';
import { WP_GET_URL } from '../lib/wordpress';
import { destinations, type TryControls } from '../destinations';
import { ControlIcon } from '../ControlIcon';
import {
	MOVE_HINT_ID,
	useDockPosition,
	type DockPosition,
} from './useDockPosition';

/**
 * The controls on phones: the round WordPress button alone, which opens a menu of
 * the bar's options. The button drags between the same six spots as the bar, and
 * the menu opens toward the middle of the screen from wherever it sits.
 */
export function PhoneDock( {
	ready,
	activePath,
	goTo,
	reset,
	switchSite,
}: TryControls ) {
	const { position, ref, handlers } = useDockPosition();
	const placement = { 'data-dock-x': position.x, 'data-dock-y': position.y };
	const buttonRef = useRef< HTMLButtonElement >( null );
	const menuRef = useRef< HTMLElement >( null );
	const menuId = useId();
	// The spot the menu was opened in: dragging the button elsewhere closes it.
	const [ openAt, setOpenAt ] = useState< DockPosition | null >( null );
	const open = openAt === position;
	const close = () => setOpenAt( null );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		const onKey = ( e: KeyboardEvent ) => {
			if ( e.key !== 'Escape' ) {
				return;
			}
			setOpenAt( null );
			buttonRef.current?.focus();
		};
		window.addEventListener( 'keydown', onKey );
		// Into the menu, so the next Tab or swipe is its first item.
		menuRef.current?.querySelector< HTMLElement >( 'button, a' )?.focus();
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ open ] );

	// Tabbing out of either end of the button and its menu closes the menu behind it.
	const onKeyDown = ( event: ReactKeyboardEvent< HTMLDivElement > ) => {
		if ( ! open || event.key !== 'Tab' ) {
			return;
		}
		const edge = event.shiftKey
			? buttonRef.current
			: menuRef.current?.querySelector( 'a:last-child' );
		if ( event.currentTarget.ownerDocument.activeElement === edge ) {
			close();
		}
	};

	// The chosen item disappears with the menu, so focus moves to the button first; that's
	// also where the reset dialog hands focus back when it closes.
	const choose = ( action: () => void ) => () => {
		close();
		buttonRef.current?.focus();
		action();
	};

	return (
		<>
			{ /* Catches taps outside the menu, including over the Playground site. Tabbing out closes it from the keyboard. */ }
			{ open && (
				// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
				<div className="try-menu-backdrop" onClick={ close } />
			) }

			{ /* Watches for Tab leaving the button and its menu. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions */ }
			<div
				ref={ ref as RefObject< HTMLDivElement > }
				{ ...placement }
				className="try-phone-dock"
				onKeyDown={ onKeyDown }
			>
				<button
					ref={ buttonRef }
					{ ...handlers }
					type="button"
					className="try-dark try-dock-collapsed"
					aria-label={
						open
							? __( 'Close WordPress controls', 'wporg' )
							: __( 'WordPress controls', 'wporg' )
					}
					aria-expanded={ open }
					aria-controls={ open ? menuId : undefined }
					aria-describedby={ MOVE_HINT_ID }
					onClick={ () => setOpenAt( open ? null : position ) }
				>
					<ControlIcon
						icon={ open ? 'close' : 'wordpress' }
						dashicon={ open ? 'no-alt' : 'wordpress' }
						size={ open ? 24 : 34 }
					/>
				</button>

				{ /* After the button, so Tab goes from it into the menu; it's placed by CSS either way. */ }
				{ open && (
					<nav
						ref={ menuRef }
						id={ menuId }
						className="try-dark try-menu"
						aria-label={ __( 'Try WordPress controls', 'wporg' ) }
					>
						{ destinations
							.filter( ( d ) => d.primary )
							.map( ( d ) => (
								<button
									key={ d.path }
									type="button"
									className="try-menu__item"
									aria-current={
										activePath === d.path
											? 'page'
											: undefined
									}
									aria-disabled={ ! ready || undefined }
									onClick={
										ready
											? choose( () => goTo( d.path ) )
											: undefined
									}
								>
									<ControlIcon
										icon={ d.icon }
										dashicon={ d.dashicon }
										size={ 24 }
									/>
									{ d.label }
								</button>
							) ) }
						<span
							className="try-menu__divider"
							aria-hidden="true"
						/>
						<button
							type="button"
							className="try-menu__item"
							aria-disabled={ ! ready || undefined }
							onClick={ ready ? choose( switchSite ) : undefined }
						>
							<ControlIcon
								icon="category"
								dashicon="screenoptions"
								size={ 24 }
							/>
							{ __( 'Try Another Site', 'wporg' ) }
						</button>
						<button
							type="button"
							className="try-menu__item"
							aria-disabled={ ! ready || undefined }
							onClick={ ready ? choose( reset ) : undefined }
						>
							<ControlIcon
								icon="rotateRight"
								dashicon="update"
								size={ 24 }
							/>
							{ __( 'Reset Site', 'wporg' ) }
						</button>
						{ /* Opens in a new tab so the visitor's Playground site keeps running. */ }
						<a
							className="try-cta try-menu__cta"
							href={ WP_GET_URL }
							target="_blank"
							rel="noopener noreferrer"
							onClick={ close }
						>
							<ControlIcon
								icon="wordpress"
								dashicon="wordpress"
							/>
							{ __( 'Get WordPress', 'wporg' ) }
							<span className="screen-reader-text">
								{ __( '(opens in a new tab)', 'wporg' ) }
							</span>
						</a>
					</nav>
				) }
			</div>
		</>
	);
}
