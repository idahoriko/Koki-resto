import path from 'path';
import { defineConfig } from 'vitest/config';

// Unit tests for front-end logic that does not need a browser (npm run test:js). Server behaviour is tested with Pest.
export default defineConfig({
    resolve: {
        alias: {
            '@': path.resolve(__dirname, './resources/js'),
        },
    },
    test: {
        include: ['tests/js/**/*.test.ts'],
        environment: 'node',
    },
});
