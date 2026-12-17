import React from 'react';
import { createRoot } from 'react-dom/client';
import jsQR from 'jsqr';
import Component, { STYLE } from './app-component.js';
window.jsQR = jsQR;

const st = document.createElement('style');
st.textContent = STYLE;
document.head.appendChild(st);
const cfg = window.BLOCKY || {};
const el = document.getElementById('blocky-root');
createRoot(el).render(React.createElement(Component, { budget: cfg.budget || 600, accent: cfg.accent || '#E0683E' }));
