/* global appLocalizer */
import React, { useEffect, useState } from 'react';
// Context
import { SettingProvider, useSetting } from '../contexts/SettingContext';
// Services
import { getTemplateData } from '../services/templateService';
// Utils

import { InputRenderer } from '@zyra/inputs';
import { getAvailableSettings, getSettingById, useModules } from '@zyra/core';
import { NavigatorComponent } from '@zyra/components';
import ShowProPopup from '../components/Popup/Popup';
import ShippingDelivery from './settings/ShippingDelivery';
import BusinessAddress from './DashboardSettings/BusinessAddress';
import MCPConnection from './DashboardSettings/MCPConnection';
import { __ } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';

interface SettingsProps {
	id: string;
}

const settings: React.FC<SettingsProps> = () => {
	const { modules } = useModules();

	const allSettings = getAvailableSettings(
		getTemplateData('dashboardSettings'),
		[]
	);

	const settingsArray = allSettings.filter((setting) => {
		if (setting.content?.hide) {
			return false;
		}
		if (setting.content.module) {
			return modules.includes(setting.content.module);
		}
		return true;
	});

	const [successMsg, setSuccessMsg] = useState<string | null>(null);

	useEffect(() => {
		if (successMsg) {
			const timer = setTimeout(() => setSuccessMsg(null), 3000);
			return () => clearTimeout(timer);
		}
	}, [successMsg]);

	const SimpleLink = ({ to, children, onClick, className }) => (
		<a href={to} onClick={onClick} className={className}>
			{children}
		</a>
	);

	const getCurrentTabFromUrl = () => {
		const hash = window.location.hash.replace(/^#/, '');
		const hashParams = new URLSearchParams(hash);
		return hashParams.get('subtab') || 'general';
	};

	const [currentTab, setCurrentTab] = useState(getCurrentTabFromUrl());

	useEffect(() => {
		const handleHashChange = () => setCurrentTab(getCurrentTabFromUrl());
		window.addEventListener('hashchange', handleHashChange);
		return () => window.removeEventListener('hashchange', handleHashChange);
	}, []);

	// Build hash URL for a given tab
	const prepareUrl = (tabId: string) => `#subtab=${tabId}`;

	// A real component (not a plain function called mid-render) -- `NavigatorComponent` calls its
	// `getForm` prop directly inside its own render pass, so a plain function here would have its
	// hooks (and the `setSetting` dispatch below) attributed to `NavigatorComponent`'s render
	// instead of its own, which is what previously caused a "Cannot update a component while
	// rendering a different component" warning (`setSetting` firing synchronously mid-render).
	// Passing `getForm={(tab) => <GetForm currentTab={tab} />}` gives this its own component
	// instance so its hooks are scoped correctly.
	const GetForm = ({
		currentTab,
	}: {
		currentTab: string | null;
	}): React.ReactElement | null => {
		// get the setting context
		const { setting, settingName, setSetting, updateSetting } =
			useSetting();
		const { modules } = useModules();

		useEffect(() => {
			if (setting?.country) {
				appLocalizer.all_store_meta = {
					...appLocalizer.all_store_meta,
					state: '',
				};
			}
		}, [setting?.country]);

		// Ensure settings context is initialized
		useEffect(() => {
			if (currentTab && settingName !== currentTab) {
				setSetting(currentTab, appLocalizer.all_store_meta || {});
			}
		}, [currentTab, settingName, setSetting]);

		useEffect(() => {
			if (settingName === currentTab) {
				appLocalizer.all_store_meta = setting;
			}
		}, [setting, settingName, currentTab]);

		if (!currentTab) {
			return null;
		}

		const settingModal = getSettingById(settingsArray, currentTab);

		const tabComponent = applyFilters(
			'multivendorx_setting_tab_component',
			null,
			currentTab
		) as React.ReactElement;

		if (tabComponent) {
			return tabComponent;
		}

		if (currentTab === 'shipping') {
			return <ShippingDelivery />;
		}
		if (currentTab === 'business-address') {
			return <BusinessAddress />;
		}
		if (currentTab === 'mcp-connection') {
			return <MCPConnection />;
		}

		return (
			<>
				{settingName === currentTab ? (
					<InputRenderer
						settings={settingModal}
						proSetting={appLocalizer.pro_settings_list}
						setting={setting}
						updateSetting={updateSetting}
						appLocalizer={appLocalizer}
						modules={modules}
						Popup={ShowProPopup}
						groupBySections={settingModal?.groupBySections}
					/>
				) : (
					<>{__('Loading...', 'multivendorx')}</>
				)}
			</>
		);
	};

	return (
		<>
			<SettingProvider>
				<NavigatorComponent
					settingContent={settingsArray}
					currentSetting={currentTab}
					getForm={(tab: string | null) => (
						<GetForm currentTab={tab} />
					)}
					prepareUrl={prepareUrl}
					appLocalizer={appLocalizer}
					variant="settings"
					Link={SimpleLink}
					menuIcon={true}
					className="admin-settings"
				/>
			</SettingProvider>
		</>
	);
};

export default settings;
