import { useState, useEffect, useCallback, useRef } from 'react';
import IMessageChat from '@/sections/IMessageChat';

function getConfig() {
  return (window as any).LISUN_CHAT_CONFIG || {};
}

export default function App() {
  const [isOpen, setIsOpen] = useState(false);
  const [hasUnread, setHasUnread] = useState(false);
  const [showTooltip, setShowTooltip] = useState(false);
  const fabRef = useRef<HTMLButtonElement>(null);
  const panelRef = useRef<HTMLDivElement>(null);

  const toggleChat = useCallback(() => {
    setIsOpen((prev) => {
      if (prev) {
        return false;
      }
      // opening — clear unread and tooltip
      setHasUnread(false);
      setShowTooltip(false);
      return true;
    });
  }, []);

  // ── Proactive tooltip / unread badge timer ──
  useEffect(() => {
    const cfg = getConfig();
    const msg = cfg.proactiveMessage;
    if (!msg) return; // 没配文字就不弹

    const delaySec = Number(cfg.proactiveDelay);
    if (delaySec <= 0) return;

    const timer = setTimeout(() => {
      setShowTooltip(true);
      setHasUnread(true);
    }, delaySec * 1000);

    return () => clearTimeout(timer);
  }, []);

  // Click outside to close
  useEffect(() => {
    const handleClick = (e: MouseEvent) => {
      if (
        isOpen &&
        panelRef.current &&
        !panelRef.current.contains(e.target as Node) &&
        fabRef.current &&
        !fabRef.current.contains(e.target as Node)
      ) {
        setIsOpen(false);
      }
    };
    document.addEventListener('mousedown', handleClick);
    return () => document.removeEventListener('mousedown', handleClick);
  }, [isOpen]);

  // Expose signalNewMessage for IMessageChat to call when new agent message arrives while closed
  const signalNewMessage = useCallback(() => {
    if (!isOpen) {
      setHasUnread(true);
    }
  }, [isOpen]);

  const dismissTooltip = useCallback((e: React.MouseEvent) => {
    e.stopPropagation();
    setShowTooltip(false);
  }, []);

  return (
    <>
      {/* ── Proactive Tooltip Bubble ── */}
      {showTooltip && (
        <div className="fab-tooltip" onClick={dismissTooltip}>
          <span className="fab-tooltip-text">
            {getConfig().proactiveMessage || ''}
          </span>
          <button className="fab-tooltip-close" onClick={dismissTooltip} aria-label="Dismiss">
            &times;
          </button>
        </div>
      )}

      {/* ── Floating Action Button ── */}
      <button
        ref={fabRef}
        onClick={toggleChat}
        className="chat-fab"
        aria-label={isOpen ? 'Close chat' : 'Open chat'}
      >
        {/* Chat bubble icon */}
        <svg
          className={`fab-icon ${isOpen ? 'fab-icon--hidden' : ''}`}
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          strokeWidth="2"
          strokeLinecap="round"
          strokeLinejoin="round"
        >
          <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
        </svg>
        {/* Close X icon */}
        <svg
          className={`fab-icon fab-icon--close ${isOpen ? '' : 'fab-icon--hidden'}`}
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          strokeWidth="2.5"
          strokeLinecap="round"
          strokeLinejoin="round"
        >
          <line x1="18" y1="6" x2="6" y2="18" />
          <line x1="6" y1="6" x2="18" y2="18" />
        </svg>
        {/* Unread badge */}
        <span className={`fab-badge ${hasUnread ? 'fab-badge--show' : ''}`}>1</span>
      </button>

      {/* ── Chat Panel ── */}
      <div ref={panelRef} className={`chat-panel ${isOpen ? 'chat-panel--open' : ''}`}>
        <IMessageChat
          onMinimize={toggleChat}
          onNewAgentMessage={signalNewMessage}
        />
      </div>
    </>
  );
}
