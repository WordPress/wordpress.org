import { __, sprintf } from '@wordpress/i18n';
import { asset } from './config';
import { emphasize } from './emphasize';
import { getReleaseArt } from './release-art';
import { TryModal } from './TryModal';

type Props = {
	open: boolean;
	onClose: () => void;
	/** The running WordPress's version ("7.1.2"), once known. */
	version: string | null;
	/** What the site is running ("Ipsum, the new default theme"), or null for plain WordPress. */
	running: string | null;
	/** Leaves the welcome for the list of sites to switch to. */
	onPickSite: () => void;
};

/**
 * Shown once WordPress has booted to orient first-time visitors.
 */
export function WelcomeModal( {
	open,
	onClose,
	version,
	running,
	onPickSite,
}: Props ) {
	const art = getReleaseArt( version );
	return (
		<TryModal
			open={ open }
			onClose={ onClose }
			labelledBy="try-welcome-title"
			className={ `try-welcome${ art ? ' try-welcome--art' : '' }` }
		>
			{ /* The running release's hero artwork from wordpress.org. */ }
			{ art && (
				<img
					className="try-welcome__art"
					src={ asset( art.src ) }
					width={ art.width }
					height={ art.height }
					alt=""
				/>
			) }

			<div className="try-welcome__content">
				{ version && (
					<p className="try-eyebrow">
						{ sprintf(
							/* translators: %s: WordPress version number, like 7.1.2. */
							__( 'WordPress %s', 'wporg' ),
							version
						) }
					</p>
				) }
				<h2
					id="try-welcome-title"
					className="try-heading try-heading--lg"
				>
					{ emphasize(
						__(
							'Howdy! Your playground is <em>ready</em>',
							'wporg'
						)
					) }
				</h2>
				<p className="try-body">
					{ running
						? sprintf(
								/* translators: %s: What the site runs, like "Ipsum, the new default theme". */
								__(
									"This is a temporary WordPress site running %s, and you're logged in as the administrator. Look around, change anything you like, and experiment freely.",
									'wporg'
								),
								running
							)
						: __(
								"This is a temporary WordPress site, and you're logged in as the administrator. Look around, change anything you like, and experiment freely.",
								'wporg'
							) }
				</p>
				{ /* So nobody builds something here expecting to keep it. */ }
				<p className="try-body">
					{ __(
						"Nothing here is saved. When you're ready for a site of your own, choose Get WordPress.",
						'wporg'
					) }
				</p>
				<div className="try-welcome__actions">
					<button
						type="button"
						className="try-btn"
						onClick={ onClose }
					>
						{ __( 'Start exploring', 'wporg' ) }
					</button>
					<button
						type="button"
						className="try-btn try-btn--text"
						onClick={ onPickSite }
					>
						{ __( 'Try another site', 'wporg' ) }
					</button>
				</div>
			</div>
		</TryModal>
	);
}
