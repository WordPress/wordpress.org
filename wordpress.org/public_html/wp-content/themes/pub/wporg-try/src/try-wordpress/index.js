/**
 * The block in the editor: a placeholder, since the demo only runs on the page itself.
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import { Placeholder } from '@wordpress/components';
import metadata from './block.json';

function Edit( { attributes } ) {
	return (
		<div { ...useBlockProps() }>
			<Placeholder
				icon="wordpress"
				label={ metadata.title }
				instructions={
					attributes.view === 'preview'
						? __(
								'Shows previews from a visitor’s Try WordPress site. It fills the whole page.',
								'wporg'
							)
						: __(
								'Runs a live WordPress site in the visitor’s browser. It fills the whole page.',
								'wporg'
							)
				}
			/>
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
