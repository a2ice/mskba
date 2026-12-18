import vue from '@vitejs/plugin-vue';
import {fileURLToPath} from 'node:url';
export default {plugins:[vue()],root:fileURLToPath(new URL('.',import.meta.url)),base:'./',publicDir:false,build:{outDir:'../../motion-dist'}};
