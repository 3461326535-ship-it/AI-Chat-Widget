/**
 * LISUN AI Chat Widget — Standalone Entry Point
 * Exposes window.LisunChat.mount() for WordPress/third-party embedding.
 */
import { createRoot } from 'react-dom/client';
import App from './App';

interface WidgetConfig {
  apiUrl?: string;
  primaryColor?: string;
  [key: string]: unknown;
}

function mount(config?: WidgetConfig) {
  // Avoid double-mount
  if (document.getElementById('lisun-chat-root')) return;

  // Publish config globally for api.ts to read
  if (config) {
    window.LISUN_CHAT_CONFIG = { ...(window.LISUN_CHAT_CONFIG || {}), ...config };
  }

  const container = document.createElement('div');
  container.id = 'lisun-chat-root';
  document.body.appendChild(container);

  createRoot(container).render(<App />);
}

// Expose globally
(window as any).LisunChat = { mount };
