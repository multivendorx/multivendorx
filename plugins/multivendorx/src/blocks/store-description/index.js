import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import {
	useBlockProps,
	BlockControls,
	AlignmentToolbar,
} from '@wordpress/block-editor';

registerBlockType('multivendorx/store-description', {
	edit: ({ attributes, setAttributes }) => {
		const blockProps = useBlockProps({
			className: 'multivendorx-store-description',
		});

		return (
			<>
				<BlockControls>
					<AlignmentToolbar
						value={attributes.align}
						onChange={(nextAlign) => {
							setAttributes({ align: nextAlign });
						}}
					/>
				</BlockControls>

				<p {...blockProps}>
					{__(
						'Welcome to our store! Explore our collection of products, discover what we offer, and find the right items to meet your needs. We are committed to providing quality products and a smooth shopping experience.',
    'multivendorx'
					)}
				</p>
			</>
		);
	},

	save: () => {
		const blockProps = useBlockProps.save();

		return (
			<p {...blockProps} className="multivendorx-store-description"></p>
		);
	},
});
