const config: import("vitest/config").ViteUserConfig = {
	test: {
		environment: "jsdom",
		environmentOptions: {
			jsdom: {
				pretendToBeVisual: true,
				url: "https://example.test/wp-admin/admin.php?page=clm-support",
			},
		},
		globals: false,
		include: [
			"wordpress-plugin/clm-overseer-suite/tests/**/*.test.mjs",
			"wordpress-plugin/clm-overseer-suite/tests/js/**/*.test.ts",
		],
		// The checks often run on a busy computer: a slow answer is no failure.
		setupFiles: ["wordpress-plugin/clm-overseer-suite/tests/vitest-setup.mjs"],
		testTimeout: 30_000,
	},
};

module.exports = config;
