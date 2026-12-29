import { resolve } from 'node:path';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

/** The analysis panel of the Joomla edit forms: one self contained script and stylesheet of the SEO module. */
export default defineConfig({
	plugins: [react()],
	define: { 'process.env.NODE_ENV': JSON.stringify('production') },
	publicDir: false,
	build: {
		outDir: resolve(import.meta.dirname, '../packages/lib_uxstudio/media/modules/seo'),
		emptyOutDir: false,
		cssCodeSplit: false,
		sourcemap: false,
		target: 'es2022',
		rollupOptions: {
			input: resolve(import.meta.dirname, 'src/seo-editor/main.tsx'),
			output: {
				format: 'iife',
				entryFileNames: 'editor.js',
				assetFileNames: 'editor[extname]',
			},
		},
	},
});
