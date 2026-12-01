import js from '@eslint/js';

export default [
  {
    ignores: [
      'node_modules/**',
      'public/css/**',
      'var/**',
      'vendor/**'
    ]
  },
  js.configs.recommended,
  {
    files: [
      'eslint.config.js',
      'playwright.config.js',
      'scripts/**/*.mjs',
      'tests/**/*.js',
      'tests/**/*.mjs'
    ],
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'module',
      globals: {
        process: 'readonly',
        console: 'readonly',
        URL: 'readonly',
        document: 'readonly'
      }
    }
  },
  {
    files: [
      'src/resources/assets/js/**/*.js'
    ],
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'script',
      globals: {
        window: 'readonly',
        document: 'readonly',
        location: 'readonly',
        sessionStorage: 'readonly',
        URL: 'readonly'
      }
    }
  },
  {
    files: [
      '*.config.cjs'
    ],
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'commonjs',
      globals: {
        module: 'readonly'
      }
    }
  }
];
