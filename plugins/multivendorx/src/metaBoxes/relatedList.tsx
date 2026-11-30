import { addFilter } from '@wordpress/hooks';
import { CardComponent, FormGroupComponent, FormGroupWrapperComponent, SelectInput } from '@zyra/components';
import { TextInput } from '@zyra/inputs';
import { __ } from '@wordpress/i18n';
import React, { useEffect, useState } from 'react';
import axios from 'axios';
// eslint-disable-next-line @typescript-eslint/no-unused-vars
const RelatedList = ({ product, setProduct, handleChange }) => {
	const [products, setProducts] = useState([]);

	useEffect(() => {
		const fetchProducts = async () => {

			try {
				const response = await axios.get(
					`${appLocalizer.apiUrl}/wc/v3/products`,
					{
						headers: {
							'X-WP-Nonce': appLocalizer.nonce,
						},
						params: {
							per_page: 100,
							page: 1,
							meta_key: 'multivendorx_store_id',
							value: appLocalizer.store_id,
						},
					}
				);

				setProducts(response.data || []);
			} catch (error) {
				console.error('Error fetching products:', error);
			}
		};

		fetchProducts();
	}, []);

	const productOptions = products
		.filter((item) => item.id !== product.id)
		.map((item) => ({
			label: item.name,
			value: item.id,
		}));

	return (
		<>
			<CardComponent
				title={__(
					'Related products - Suggest other products from your shop',
					'multivendorx'
				)}
				titleIcon="multi-product"
				desc={__(
					'Help customers discover more of what you sell - great for increasing your average order size.',
					'multivendorx'
				)}
			>
				<FormGroupWrapperComponent>
					<FormGroupComponent
						cols={6}
						label={__(
							'Recommend alongside this product',
							'multivendorx'
						)}
						desc={__(
							'Shown as "You might also like" on the product page.',
							'multivendorx'
						)}
					>
						<SelectInput
							type="multi-select"
							name="cross_sell_ids"
							options={productOptions}
							value={product.cross_sell_ids || []}
							onChange={(value) => handleChange('cross_sell_ids', value)}
						/>
					</FormGroupComponent>
					<FormGroupComponent
						cols={6}
						label={__(
							'Offer as an add-on at checkout',
							'multivendorx'
						)}
						desc={__(
							'Suggested when a customer adds this item to their cart.',
							'multivendorx'
						)}
					>
						<SelectInput
							type="multi-select"
							name="upsell_ids"
							options={productOptions}
							value={product.upsell_ids || []}
							onChange={(value) => handleChange('upsell_ids', value)}
						/>
					</FormGroupComponent>
				</FormGroupWrapperComponent>
			</CardComponent>
		</>
	);
};

addFilter(
	'multivendorx_add_product_middle_section',
	'multivendorx/related_list',
	(content, product, setProduct, handleChange, productFields) => {
		return (
			<>
				{content}
				{productFields.includes('linked_product') && (
					<RelatedList
						product={product}
						setProduct={setProduct}
						handleChange={handleChange}
					/>
				)}
			</>
		);
	},
	40
);
