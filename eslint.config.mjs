import { defineConfig, globalIgnores } from "eslint/config";
import tseslint from "typescript-eslint";

// Lints the WordPress plugin's JavaScript assets, JS/TS tests, plugin bin/
// scripts, and root JS/TS tooling configs (see the "lint" script in
// package.json). Enforces typescript-eslint's recommended rules at error
// severity with zero warnings permitted.
export default defineConfig([
  globalIgnores([
    "android-app/**/build/**",
    "wordpress-plugin/**/vendor/**",
    "wordpress-plugin/clm-overseer-suite/assets/pdfjs/**",
    "wordpress-plugin/dist/**",
  ]),
  ...tseslint.configs.recommended,
  {
    rules: {
      "no-var": "error",
      "prefer-const": "error",
      "@typescript-eslint/no-unused-vars": "error",
      "@typescript-eslint/no-unused-expressions": "error",
    },
  },
]);
