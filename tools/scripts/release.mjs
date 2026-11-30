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
// `release/<slug>/` -- rewrite those to absolute paths so they still resolve. The same relative
// url is also pinned into composer.lock (each path package's `dist.url`, read back under
// `transport-options.relative: true`), so that needs the same rewrite or `composer install`
// resolves it against the lock file's own (wrong) location instead of composer.json's. Both
// copies are removed right after the install, so reformatting them here is harmless.
const absolutizePathRepoUrl = (url) =>
	path.isAbsolute(url)
		? url
		: path.resolve(
				pluginRoot,
				url
			);

const rewriteJsonFile = (file, rewrite) => {
	if (!fs.existsSync(file)) {
		return;
	}

	fs.writeJsonSync(
		file,
		rewrite(fs.readJsonSync(file)),
		{ spaces: 4 }
	);
};

rewriteJsonFile(
	path.join(buildDir, 'composer.json'),
	(composer) => ({
		...composer,
		repositories: (composer.repositories || []).map(
			(repository) =>
				repository?.type === 'path'
					? {
							...repository,
							url: absolutizePathRepoUrl(
								repository.url
							)
						}
					: repository
		)
	})
);

rewriteJsonFile(
	path.join(buildDir, 'composer.lock'),
	(lock) => {
		const absolutizeLockedPackages = (packages) =>
			(packages || []).map((pkg) =>
				pkg?.dist?.type === 'path'
					? {
							...pkg,
							dist: {
								...pkg.dist,
								url: absolutizePathRepoUrl(
									pkg.dist.url
								)
							}
						}
					: pkg
			);

		return {
			...lock,
			packages: absolutizeLockedPackages(
				lock.packages
			),
			'packages-dev': absolutizeLockedPackages(
				lock['packages-dev']
			)
		};
	}
);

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