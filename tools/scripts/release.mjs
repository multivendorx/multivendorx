import fs from 'fs-extra';
import path from 'path';
import chalk from 'chalk';
import { execSync } from 'child_process';

import {
	getPackage,
	getPluginRoot,
	getPluginSlug,
} from './utils/package.mjs';

const pluginRoot =
	getPluginRoot();

const {
	version,
	mainPluginFile
} = getPackage();

const pluginSlug =
	getPluginSlug();

const releaseDir = path.join(
	pluginRoot,
	'release'
);

const buildDir = path.join(
	releaseDir,
	pluginSlug
);

const zipName =
	`${pluginSlug}-v${version}.zip`;

const includeFiles = [
	'assets',
	'classes',
	'languages',
	'templates',
	'modules',
	'vendor',
	'readme.txt',
	'config.php',
	'wpml-config.xml',
	'composer.json',
	'composer.lock',
	mainPluginFile
];

fs.removeSync(buildDir);

fs.ensureDirSync(buildDir);

console.log(
	chalk.cyan(
		`📦 Preparing ${pluginSlug}`
	)
);

for (const file of includeFiles) {
	const source = path.join(
		pluginRoot,
		file
	);

	if (!fs.existsSync(source)) {
		continue;
	}

	fs.copySync(
		source,
		path.join(buildDir, file)
	);
}

// A `path` repository's url is relative to the plugin root, but composer runs below in
// `release/<slug>/` -- rewrite those to absolute paths so they still resolve. This copy of
// composer.json is removed right after the install, so reformatting it here is harmless.
const buildComposerFile = path.join(
	buildDir,
	'composer.json'
);

if (fs.existsSync(buildComposerFile)) {
	const buildComposer =
		fs.readJsonSync(buildComposerFile);

	if (Array.isArray(buildComposer.repositories)) {
		buildComposer.repositories =
			buildComposer.repositories.map(
				(repository) =>
					repository?.type === 'path' &&
					!path.isAbsolute(repository.url)
						? {
								...repository,
								url: path.resolve(
									pluginRoot,
									repository.url
								)
							}
						: repository
			);

		fs.writeJsonSync(
			buildComposerFile,
			buildComposer,
			{ spaces: 4 }
		);
	}
}

execSync(
	'composer install --no-dev --optimize-autoloader',
	{
		cwd: buildDir,
		stdio: 'inherit'
	}
);

fs.removeSync(
	path.join(
		buildDir,
		'composer.json'
	)
);

fs.removeSync(
	path.join(
		buildDir,
		'composer.lock'
	)
);

execSync(
	`zip -rq ${zipName} ${pluginSlug}`,
	{
		cwd: releaseDir,
		stdio: 'inherit'
	}
);

fs.removeSync(buildDir);

console.log(
	chalk.green(
		`✔ Release created: ${zipName}`
	)
);