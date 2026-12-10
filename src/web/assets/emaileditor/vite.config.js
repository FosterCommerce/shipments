import { resolve } from 'node:path';
import { defineConfig } from 'vite';

// Built into dist and committed, like the plugin's other CP assets, so installs need no Node
export default defineConfig({
	build: {
		outDir: resolve(import.meta.dirname, 'dist'),
		emptyOutDir: true,
		lib: {
			entry: resolve(import.meta.dirname, 'src/email-editor.js'),
			name: 'ShipmentsEmailEditor',
			formats: ['iife'],
			fileName: () => 'email-editor.js',
		},
		cssCodeSplit: false,
		minify: true,
		rollupOptions: {
			output: {
				assetFileNames: 'email-editor.[ext]',
			},
		},
	},
});
