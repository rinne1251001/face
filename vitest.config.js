import { defineConfig } from 'vitest/config';

// JavaScript のテスト（npm test）
//   画面を作るときの vite.config.js（Laravel・Tailwind・フォントの取得）は使わない
export default defineConfig({
    test: {
        environment: 'node', // ブラウザの部品のうち、使うものだけを tests/js/support.js で用意する
        include: ['tests/js/**/*.test.js'],
    },
});
