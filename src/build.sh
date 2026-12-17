#!/bin/sh
# Zostaví assets/app.js z návrhu Main.dc.html (rovnaký súbor ako v artefakte).
set -e
cd "$(dirname "$0")"
[ -d node_modules ] || npm install --silent react@18 react-dom@18 jsqr esbuild
python3 dc2react.py Main.dc.html app-component.js
npx esbuild main.js --bundle --minify --format=iife --target=safari15 --define:process.env.NODE_ENV='"production"' --outfile=../assets/app.js --log-level=warning
rm -f app-component.js
echo "Hotovo: assets/app.js"
