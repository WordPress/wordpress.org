import { useState, type KeyboardEvent } from 'react';
import { __ } from '@wordpress/i18n';
import { tryBlueprints } from './blueprint';
import { asset } from './config';
import { emphasize } from './emphasize';
import { TryModal } from './TryModal';
import { useIsPhone } from './useIsPhone';

type Props = {
	open: boolean;
	/** The site that's running. */
	currentId: string;
	onCancel: () => void;
	onSwitch: ( blueprintId: string ) => void;
};

/**
 * The sites a visitor can try (`tryBlueprints`), each with a picture. Switching boots
 * the chosen one from scratch, so it asks here rather than in a second dialog.
 */
export function SitesModal( { open, currentId, onCancel, onSwitch }: Props ) {
	return (
		<TryModal
			open={ open }
			onClose={ onCancel }
			labelledBy="try-sites-title"
			className="try-sites"
		>
			{ /* Mounted with the dialog, so each opening starts on the running site. */ }
			<SitePicker
				currentId={ currentId }
				onCancel={ onCancel }
				onSwitch={ onSwitch }
			/>
		</TryModal>
	);
}

function SitePicker( {
	currentId,
	onCancel,
	onSwitch,
}: Omit< Props, 'open' > ) {
	const [ chosenId, setChosenId ] = useState( currentId );
	const changed = chosenId !== currentId;
	const cancel = (
		<button
			key="cancel"
			type="button"
			className="try-btn try-btn--text"
			onClick={ onCancel }
		>
			{ __( 'Cancel', 'wporg' ) }
		</button>
	);
	const confirm = (
		<button
			key="confirm"
			type="button"
			className="try-btn"
			disabled={ ! changed }
			onClick={ () => onSwitch( chosenId ) }
		>
			{ __( 'Switch site', 'wporg' ) }
		</button>
	);
	// As in ResetModal: the main button last in a row, first in a phone's stack.
	const actions = useIsPhone() ? [ confirm, cancel ] : [ cancel, confirm ];

	// A radio group is one stop for Tab, and the arrow keys move through it, choosing as they go.
	const onKeyDown = ( event: KeyboardEvent< HTMLDivElement > ) => {
		// The cards run right to left on a right-to-left page, and so do the arrows.
		const forward =
			getComputedStyle( event.currentTarget ).direction === 'rtl'
				? -1
				: 1;
		const steps: Record< string, number > = {
			ArrowRight: forward,
			ArrowDown: 1,
			ArrowLeft: -forward,
			ArrowUp: -1,
		};
		const count = tryBlueprints.length;
		const at = tryBlueprints.findIndex( ( site ) => site.id === chosenId );
		let next: number;
		if ( event.key in steps ) {
			next = ( at + steps[ event.key ] + count ) % count;
		} else if ( event.key === 'Home' ) {
			next = 0;
		} else if ( event.key === 'End' ) {
			next = count - 1;
		} else {
			return;
		}
		event.preventDefault();
		setChosenId( tryBlueprints[ next ].id );
		( event.currentTarget.children[ next ] as HTMLElement ).focus();
	};

	return (
		<>
			<h2 id="try-sites-title" className="try-heading">
				{ emphasize( __( 'Try another <em>site</em>', 'wporg' ) ) }
			</h2>
			<p className="try-body">
				{ __(
					'Each one is a real WordPress site with its own theme and content.',
					'wporg'
				) }
			</p>

			{ /* Focus sits on the chosen radio inside the group, not on the group. */ }
			{ /* eslint-disable-next-line jsx-a11y/interactive-supports-focus */ }
			<div
				className="try-sites__grid"
				role="radiogroup"
				aria-labelledby="try-sites-title"
				onKeyDown={ onKeyDown }
			>
				{ tryBlueprints.map( ( site ) => (
					<button
						key={ site.id }
						type="button"
						role="radio"
						aria-checked={ site.id === chosenId }
						tabIndex={ site.id === chosenId ? 0 : -1 }
						className="try-site"
						onClick={ () => setChosenId( site.id ) }
					>
						<span className="try-site__preview">
							{ /* Already loaded: TryWordPress fetches these pictures while the site boots. */ }
							<img
								src={ asset( site.preview ) }
								width={ 640 }
								height={ 400 }
								alt=""
							/>
							{ site.id === currentId && (
								<span className="try-site__current">
									{ __( 'Current', 'wporg' ) }
								</span>
							) }
						</span>
						<span className="try-site__text">
							<span className="try-site__theme">
								{ site.theme }
							</span>
							<span className="try-site__name">
								{ site.design }
							</span>
							<span className="try-site__description">
								{ site.description }
							</span>
						</span>
					</button>
				) ) }
			</div>

			<div className="try-modal__actions try-sites__actions">
				<p className="try-sites__note" aria-live="polite">
					{ changed &&
						__(
							"Switching starts a fresh site. Anything you've changed here will be gone.",
							'wporg'
						) }
				</p>
				{ actions }
			</div>
		</>
	);
}
