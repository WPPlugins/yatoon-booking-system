/**
 * Rebuild the Free plugin's generated browser assets using the readable files
 * shipped alongside them. Run from this directory after npm ci.
 */
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { minify } = require('terser');
const csso = require('csso');
const rtlcss = require('rtlcss');

const root = path.resolve(process.argv[2] || path.join(__dirname, '..'));
const jsDir = path.join(root, 'assets/js');
const cssDir = path.join(root, 'assets/css');
const read = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8');
const write = (dir, file, source) => fs.writeFileSync(path.join(dir, file), source);

async function javascript() {
    for (const output of fs.readdirSync(jsDir).filter(file => file.endsWith('.min.js') && file !== 'frontend.bundle.min.js')) {
        const input = output.replace('.min.js', '.js');
        const result = await minify(read(jsDir, input), { compress: true, mangle: true });
        write(jsDir, output, result.code);
    }
    const parts = ['frontend', 'frontend-flow', 'frontend-cart', 'frontend-boot'];
    write(jsDir, 'frontend.bundle.min.js', parts.map(part => read(jsDir, part + '.min.js')).join(';\n'));
}

function stylesheets() {
    for (const output of fs.readdirSync(cssDir).filter(file => /\.min(?:-rtl)?\.css$/.test(file) && !file.includes('.bundle.'))) {
        const rtl = output.endsWith('-rtl.css');
        const stem = output.replace(/\.min(?:-rtl)?\.css$/, '');
        const direction = stem + '-rtl.css';
        const plain = stem + '.css';
        const hasRtl = rtl && fs.existsSync(path.join(cssDir, direction));
        const input = hasRtl ? direction : fs.existsSync(path.join(cssDir, plain)) ? plain : 'src/' + plain;
        let source = read(cssDir, input);
        if (rtl && !hasRtl) source = rtlcss.process(source);
        write(cssDir, output, csso.minify(source, { restructure: false }).css);
    }

    const join = (output, parts) => {
        write(cssDir, output, csso.minify(parts.map(part => read(cssDir, part)).join('\n'), { restructure: false }).css);
    };
    for (const suffix of ['', '-rtl']) {
        join('yatoon-booking-core.bundle.min' + suffix + '.css', [
            'yatoon-theme-isolation.css',
            'yatoon-booking-core.min' + suffix + '.css',
        ]);
        join('yatoon-booking-layers.bundle.min' + suffix + '.css', [
            'yatoon-color-schemes.min' + suffix + '.css',
            'yatoon-service-image-frame.css',
            'yatoon-theme-armor-4723.css',
            'yatoon-booking-responsive.min' + suffix + '.css',
        ]);
    }
    join('yatoon-booking-extras.bundle.min.css', [
        'yatoon-seasonal-viewport-4781.css',
        'yatoon-booking-discovery.css',
    ]);
}

function updateManifest() {
    const manifest = 'yatoon-asset-manifest.json';
    const data = JSON.parse(read(jsDir, manifest));
    for (const [keys, dir] of [[['inputs', 'outputs'], jsDir], [['css_inputs', 'css_outputs', 'css_bundles'], cssDir]]) {
        for (const key of keys) {
            for (const asset of Object.keys(data[key] || {})) {
                const target = path.join(dir, asset);
                if (!fs.existsSync(target)) {
                    delete data[key][asset];
                    continue;
                }
                const bytes = fs.readFileSync(target);
                data[key][asset] = { sha256: crypto.createHash('sha256').update(bytes).digest('hex'), bytes: bytes.length };
            }
        }
    }
    write(jsDir, manifest, JSON.stringify(data) + '\n');
}

javascript().then(() => {
    stylesheets();
    updateManifest();
}).catch(error => {
    console.error(error);
    process.exitCode = 1;
});
