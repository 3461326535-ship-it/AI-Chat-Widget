import { useState, useRef, useEffect, useCallback } from 'react';
import { processMessage, generateId } from '@/lib/chatEngine';
import { sendChatMessage, closeChatSession, submitLeadForm } from '@/lib/api';
import type { LeadFormData } from '@/lib/api';
import type { ChatMessage } from '@/lib/chatEngine';
import ChatSuggestions from '@/sections/ChatSuggestions';

/* ── LISUN Chat Widget — FAB-expandable panel style ── */

const AGENT_AVATAR = (window as any).LISUN_CHAT_CONFIG?.logoUrl || '/logo.png';

/* SVG fallback — shown when logo image can't load (wrong host, CORS, etc.) */
const AVATAR_FALLBACK = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><rect fill="#0088cc" width="40" height="40" rx="20"/><text x="20" y="27" text-anchor="middle" fill="white" font-size="20" font-family="Arial,sans-serif" font-weight="bold">L</text></svg>');

function handleImgError(e: React.SyntheticEvent<HTMLImageElement>) {
  const img = e.currentTarget;
  if (img.src !== AVATAR_FALLBACK) {
    img.src = AVATAR_FALLBACK;
  }
}

const COUNTRY_CODES = [
  { code: '+86', flag: '🇨🇳', name: 'China', placeholder: '138 0000 0000', iso: 'CN' },
  { code: '+1', flag: '🇺🇸', name: 'United States', placeholder: '(555) 000-0000', iso: 'US' },
  { code: '+1', flag: '🇨🇦', name: 'Canada', placeholder: '(555) 000-0000', iso: 'CA' },
  { code: '+44', flag: '🇬🇧', name: 'United Kingdom', placeholder: '7700 000000', iso: 'GB' },
  { code: '+49', flag: '🇩🇪', name: 'Germany', placeholder: '0170 0000000', iso: 'DE' },
  { code: '+33', flag: '🇫🇷', name: 'France', placeholder: '06 00 00 00 00', iso: 'FR' },
  { code: '+39', flag: '🇮🇹', name: 'Italy', placeholder: '300 0000000', iso: 'IT' },
  { code: '+34', flag: '🇪🇸', name: 'Spain', placeholder: '600 000 000', iso: 'ES' },
  { code: '+81', flag: '🇯🇵', name: 'Japan', placeholder: '090-0000-0000', iso: 'JP' },
  { code: '+82', flag: '🇰🇷', name: 'South Korea', placeholder: '010-0000-0000', iso: 'KR' },
  { code: '+91', flag: '🇮🇳', name: 'India', placeholder: '98765 00000', iso: 'IN' },
  { code: '+7', flag: '🇷🇺', name: 'Russia', placeholder: '900 000-00-00', iso: 'RU' },
  { code: '+55', flag: '🇧🇷', name: 'Brazil', placeholder: '(11) 90000-0000', iso: 'BR' },
  { code: '+52', flag: '🇲🇽', name: 'Mexico', placeholder: '55 0000 0000', iso: 'MX' },
  { code: '+54', flag: '🇦🇷', name: 'Argentina', placeholder: '11 0000-0000', iso: 'AR' },
  { code: '+61', flag: '🇦🇺', name: 'Australia', placeholder: '400 000 000', iso: 'AU' },
  { code: '+971', flag: '🇦🇪', name: 'UAE', placeholder: '50 000 0000', iso: 'AE' },
  { code: '+966', flag: '🇸🇦', name: 'Saudi Arabia', placeholder: '50 000 0000', iso: 'SA' },
  { code: '+90', flag: '🇹🇷', name: 'Turkey', placeholder: '500 000 00 00', iso: 'TR' },
  { code: '+98', flag: '🇮🇷', name: 'Iran', placeholder: '912 000 0000', iso: 'IR' },
  { code: '+20', flag: '🇪🇬', name: 'Egypt', placeholder: '100 000 0000', iso: 'EG' },
  { code: '+27', flag: '🇿🇦', name: 'South Africa', placeholder: '71 000 0000', iso: 'ZA' },
  { code: '+234', flag: '🇳🇬', name: 'Nigeria', placeholder: '800 000 0000', iso: 'NG' },
  { code: '+62', flag: '🇮🇩', name: 'Indonesia', placeholder: '812-0000-0000', iso: 'ID' },
  { code: '+60', flag: '🇲🇾', name: 'Malaysia', placeholder: '12-000 0000', iso: 'MY' },
  { code: '+66', flag: '🇹🇭', name: 'Thailand', placeholder: '80-000-0000', iso: 'TH' },
  { code: '+84', flag: '🇻🇳', name: 'Vietnam', placeholder: '90 000 00 00', iso: 'VN' },
  { code: '+63', flag: '🇵🇭', name: 'Philippines', placeholder: '912 000 0000', iso: 'PH' },
  { code: '+65', flag: '🇸🇬', name: 'Singapore', placeholder: '8123 0000', iso: 'SG' },
  { code: '+31', flag: '🇳🇱', name: 'Netherlands', placeholder: '06 00000000', iso: 'NL' },
  { code: '+32', flag: '🇧🇪', name: 'Belgium', placeholder: '470 00 00 00', iso: 'BE' },
  { code: '+46', flag: '🇸🇪', name: 'Sweden', placeholder: '70-000 00 00', iso: 'SE' },
  { code: '+47', flag: '🇳🇴', name: 'Norway', placeholder: '900 00 000', iso: 'NO' },
  { code: '+45', flag: '🇩🇰', name: 'Denmark', placeholder: '20 00 00 00', iso: 'DK' },
  { code: '+358', flag: '🇫🇮', name: 'Finland', placeholder: '40 000 0000', iso: 'FI' },
  { code: '+48', flag: '🇵🇱', name: 'Poland', placeholder: '500 000 000', iso: 'PL' },
  { code: '+380', flag: '🇺🇦', name: 'Ukraine', placeholder: '50 000 0000', iso: 'UA' },
  { code: '+351', flag: '🇵🇹', name: 'Portugal', placeholder: '910 000 000', iso: 'PT' },
  { code: '+41', flag: '🇨🇭', name: 'Switzerland', placeholder: '76 000 00 00', iso: 'CH' },
  { code: '+43', flag: '🇦🇹', name: 'Austria', placeholder: '600 0000000', iso: 'AT' },
  { code: '+1', flag: '🇨🇦', name: 'Canada', placeholder: '(555) 000-0000', iso: 'CA' },
  { code: '+56', flag: '🇨🇱', name: 'Chile', placeholder: '9 0000 0000', iso: 'CL' },
  { code: '+57', flag: '🇨🇴', name: 'Colombia', placeholder: '300 000 0000', iso: 'CO' },
  { code: '+51', flag: '🇵🇪', name: 'Peru', placeholder: '900 000 000', iso: 'PE' },
];

function delayBetweenChunks(textLength: number): number {
  const cfg = (window as any).LISUN_CHAT_CONFIG || {};
  const base = cfg.chunkDelayBase ?? 1500;
  const perChar = cfg.chunkDelayPerChar ?? 8;
  const max = cfg.chunkDelayMax ?? 5000;
  return Math.min(base + textLength * perChar, max);
}

function splitResponse(text: string): string[] {
  if (!text || text.length <= 600) return [text];
  const paragraphs = text.split(/\n\n+/).map((p) => p.trim()).filter(Boolean);
  if (paragraphs.length <= 1) return [text];
  const chunks: string[] = [];
  let i = 0;
  while (i < paragraphs.length) {
    const current = paragraphs[i];
    if (current.length < 60 && i + 1 < paragraphs.length) {
      chunks.push(current + '\n' + paragraphs[i + 1]);
      i += 2;
    } else {
      chunks.push(current);
      i++;
    }
  }
  return chunks.length > 0 ? chunks : [text];
}

/* ── Typing Indicator ── */
function TypingIndicator() {
  return (
    <div className="msg-appear flex items-end gap-2.5 px-4">
      <div className="w-8 h-8 rounded-full bg-[#0088cc] flex items-center justify-center flex-shrink-0 self-end mb-0.5 shadow-sm overflow-hidden">
        <img src={AGENT_AVATAR} alt="LISUN" className="w-full h-full object-cover" onError={handleImgError} />
      </div>
      <div className="typing-bubble">
        <span className="typing-dot-dot" />
        <span className="typing-dot-dot" />
        <span className="typing-dot-dot" />
      </div>
    </div>
  );
}

/* ── Message Bubble ── */
function MessageBubble({ msg, showAvatar }: { msg: ChatMessage; showAvatar: boolean }) {
  const isUser = msg.role === 'user';

  const formatContent = (content: string) => {
    return content.split('\n').map((line, i) => {
      if (line === '') return <br key={i} />;
      const parts = line.split(/(\*\*.*?\*\*)/g);
      return (
        <p key={i} className="message-text" style={{ marginBottom: i > 0 ? '3px' : '0' }}>
          {parts.map((part, j) => {
            if (part.startsWith('**') && part.endsWith('**')) {
              return <strong key={j}>{part.slice(2, -2)}</strong>;
            }
            return <span key={j}>{part}</span>;
          })}
        </p>
      );
    });
  };

  if (isUser) {
    return (
      <div className="msg-appear flex items-end gap-2.5 px-4 justify-end">
        <div className="max-w-[75%]">
          <div className="msg-bubble-user px-3.5 py-2.5">
            <div className="text-[14px] leading-relaxed text-white">
              {formatContent(msg.content)}
            </div>
          </div>
        </div>
        {showAvatar && (
          <div className="w-8 h-8 rounded-full bg-[#c7c7cc] flex items-center justify-center text-white text-[9px] font-bold flex-shrink-0 self-end mb-0.5 shadow-sm">
            ME
          </div>
        )}
      </div>
    );
  }

  return (
    <div className="msg-appear flex items-end gap-2.5 px-4">
      {showAvatar ? (
        <div className="w-8 h-8 rounded-full bg-[#0088cc] flex items-center justify-center flex-shrink-0 self-end mb-0.5 shadow-sm overflow-hidden">
          <img src={AGENT_AVATAR} alt="LISUN" className="w-full h-full object-cover" onError={handleImgError} />
        </div>
      ) : (
        <div className="w-8 flex-shrink-0" />
      )}
      <div className="max-w-[75%]">
        <div className="msg-bubble-agent px-3.5 py-2.5">
          <div className="text-[14px] leading-relaxed text-[#1f2937]">
            {formatContent(msg.content)}
          </div>
        </div>
      </div>
    </div>
  );
}

/* ── Props ── */
interface Props {
  onMinimize: () => void;
  onNewAgentMessage: () => void;
}

/* ── Main Chat Component ── */
export default function IMessageChat({ onMinimize, onNewAgentMessage }: Props) {
  const [messages, setMessages] = useState<ChatMessage[]>([
    {
      id: generateId(),
      role: 'ai',
      content:
        'Hello! Welcome to **LISUN Electronics**. We manufacture lighting & electrical test instruments, exporting to 150+ countries since 2003.\n\nHow can I help you today?',
      timestamp: new Date(),
      pattern: 'ai:greeting',
    },
  ]);
  const [input, setInput] = useState('');
  const [isTyping, setIsTyping] = useState(false);
  const [leadSubmitted, setLeadSubmitted] = useState(false);
  const [leadForm, setLeadForm] = useState<LeadFormData>({
    lastName: '',
    firstName: '',
    company: '',
    phone: '',
    email: '',
    message: '',
  });
  const [leadSending, setLeadSending] = useState(false);
  const [phoneCountryIso, setPhoneCountryIso] = useState('CN');
  const [phoneDropdownOpen, setPhoneDropdownOpen] = useState(false);
  const [leadError, setLeadError] = useState('');

  const phoneCountry = COUNTRY_CODES.find((c) => c.iso === phoneCountryIso) || COUNTRY_CODES[0];

  // Detect country from IP and set default phone code
  useEffect(() => {
    fetch('https://ipapi.co/json/')
      .then((r) => r.json())
      .then((data: { country_code?: string }) => {
        if (data.country_code) {
          const match = COUNTRY_CODES.find((c) => c.iso === data.country_code);
          if (match) setPhoneCountryIso(match.iso);
        }
      })
      .catch(() => { /* keep default CN */ });
  }, []);

  // Close phone dropdown on outside click
  useEffect(() => {
    if (!phoneDropdownOpen) return;
    const handler = (e: MouseEvent) => {
      if (phoneDropdownRef.current && !phoneDropdownRef.current.contains(e.target as Node)) {
        setPhoneDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [phoneDropdownOpen]);

  const messagesEndRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const isOpenRef = useRef(true);
  const inactivityTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const wrapupTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const nudgeSentRef = useRef(false);
  const conversationEndedRef = useRef(false);
  const phoneDropdownRef = useRef<HTMLDivElement>(null);
  const chatContainerRef = useRef<HTMLDivElement>(null);
  const isNearBottomRef = useRef(true);
  const [showScrollBtn, setShowScrollBtn] = useState(false);

  // Track whether panel is open for unread badge
  useEffect(() => {
    isOpenRef.current = true;
    return () => { isOpenRef.current = false; };
  }, []);

  const scrollToBottom = (force = false) => {
    const el = chatContainerRef.current;
    if (!el) return;
    if (force || isNearBottomRef.current) {
      el.scrollTo({ top: el.scrollHeight, behavior: force ? 'auto' : 'smooth' });
    }
  };

  const handleChatScroll = () => {
    const el = chatContainerRef.current;
    if (!el) return;
    const nearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 120;
    isNearBottomRef.current = nearBottom;
    setShowScrollBtn(!nearBottom);
  };

  useEffect(() => {
    scrollToBottom();
  }, [messages, isTyping]);

  // ── Inactivity timer: 5 min → nudge → 2 min → close+email ──
  const clearTimers = useCallback(() => {
    if (inactivityTimerRef.current) { clearTimeout(inactivityTimerRef.current); inactivityTimerRef.current = null; }
    if (wrapupTimerRef.current) { clearTimeout(wrapupTimerRef.current); wrapupTimerRef.current = null; }
  }, []);

  const endConversation = useCallback(async () => {
    if (conversationEndedRef.current) return;
    conversationEndedRef.current = true;
    clearTimers();
    try {
      const result = await closeChatSession();
      setMessages((prev) => [
        ...prev,
        {
          id: generateId(),
          role: 'ai',
          content: result.response,
          timestamp: new Date(),
        },
      ]);
    } catch {
      setMessages((prev) => [
        ...prev,
        {
          id: generateId(),
          role: 'ai',
          content: 'Your inquiry has been submitted! Our sales team will reach out within 24 hours. If you have urgent questions, email Sales@Lisungroup.com. Have a great day!',
          timestamp: new Date(),
        },
      ]);
    }
  }, [clearTimers]);

  const sendNudge = useCallback(() => {
    if (nudgeSentRef.current || conversationEndedRef.current) return;
    nudgeSentRef.current = true;
    setMessages((prev) => [
      ...prev,
      {
        id: generateId(),
        role: 'ai',
        content: 'Do you have any other questions? If not, I\'ll wrap up and send your inquiry to our sales team.',
        timestamp: new Date(),
        pattern: 'ai:nudge',
      },
    ]);
    // Start 2-min wrap-up timer
    wrapupTimerRef.current = setTimeout(() => {
      endConversation();
    }, 2 * 60 * 1000);
  }, [endConversation]);

  const resetInactivityTimer = useCallback(() => {
    if (conversationEndedRef.current) return;
    clearTimers();
    nudgeSentRef.current = false;
    inactivityTimerRef.current = setTimeout(() => {
      sendNudge();
    }, 3 * 60 * 1000);
  }, [clearTimers, sendNudge]);

  // Cleanup timers on unmount
  useEffect(() => {
    return () => clearTimers();
  }, [clearTimers]);

  const sendMessage = useCallback(
    async (text: string) => {
      const trimmed = text.trim();
      if (!trimmed || isTyping) return;

      const userMsg: ChatMessage = {
        id: generateId(),
        role: 'user',
        content: trimmed,
        timestamp: new Date(),
      };

      setMessages((prev) => [...prev, userMsg]);
      setInput('');
      setIsTyping(true);
      try {
        const history = messages.slice(-10).map((m) => ({
          role: m.role === 'user' ? 'user' as const : 'ai' as const,
          content: m.content,
        }));
        const result = await sendChatMessage(trimmed, history);

        const pattern = result.source === 'deepseek' && result.sources.length > 0
          ? `ai:${result.sources.map((s) => s.code).join(', ')}`
          : result.source === 'fallback'
            ? 'ai:fallback'
            : undefined;

        const chunks = splitResponse(result.response);

        for (let i = 0; i < chunks.length; i++) {
          const isFirst = i === 0;
          setMessages((prev) => [
            ...prev,
            {
              id: generateId(),
              role: 'ai' as const,
              content: chunks[i],
              pattern: isFirst ? pattern : undefined,
              timestamp: new Date(),
            },
          ]);

          if (i < chunks.length - 1) {
            await new Promise((r) => setTimeout(r, delayBetweenChunks(chunks[i + 1].length)));
          }
        }

        // Signal new message for unread badge
        onNewAgentMessage();
        // Reset inactivity timer after AI responds
        resetInactivityTimer();
      } catch (err) {
        console.warn('DeepSeek API unreachable, falling back to regex engine:', err);
        const regexResult = processMessage(trimmed);

        const chunks = splitResponse(regexResult.response);

        for (let i = 0; i < chunks.length; i++) {
          const isFirst = i === 0;
          setMessages((prev) => [
            ...prev,
            {
              id: generateId(),
              role: 'ai' as const,
              content: chunks[i],
              pattern: isFirst && regexResult.patternName ? `regex:${regexResult.patternName}` : undefined,
              timestamp: new Date(),
            },
          ]);

          if (i < chunks.length - 1) {
            await new Promise((r) => setTimeout(r, delayBetweenChunks(chunks[i + 1].length)));
          }
        }

        onNewAgentMessage();
        resetInactivityTimer();
      } finally {
        setIsTyping(false);
      }
    },
    [isTyping, messages, onNewAgentMessage, resetInactivityTimer]
  );

  const onSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    sendMessage(input);
  };

  const handleCloseChat = async () => {
    if (conversationEndedRef.current) return;
    conversationEndedRef.current = true;
    clearTimers();
    try {
      const result = await closeChatSession();
      setMessages((prev) => [
        ...prev,
        {
          id: generateId(),
          role: 'ai',
          content: result.response,
          timestamp: new Date(),
        },
      ]);
    } catch {
      setMessages((prev) => [
        ...prev,
        {
          id: generateId(),
          role: 'ai',
          content: 'Your inquiry has been submitted! Our sales team will reach out within 24 hours. If you have urgent questions, email Sales@Lisungroup.com. Have a great day!',
          timestamp: new Date(),
        },
      ]);
    }
  };

  const updateLeadField = (field: keyof LeadFormData, value: string) => {
    setLeadForm((prev) => ({ ...prev, [field]: value }));
    if (leadError) setLeadError('');
  };

  const handleLeadSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const { lastName, firstName, company, phone, email, message } = leadForm;
    if (!lastName.trim() || !firstName.trim() || !company.trim() || !phone.trim() || !email.trim() || !message.trim()) {
      setLeadError('All fields are required.');
      return;
    }
    // Basic email check
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) {
      setLeadError('Please enter a valid email address.');
      return;
    }
    setLeadSending(true);
    setLeadError('');
    try {
      const fullPhone = phoneCountry.code + ' ' + phone.trim();
      await submitLeadForm({ ...leadForm, phone: fullPhone });

      // Let AI generate a natural personalized greeting
      const introMsg = `My name is ${firstName.trim()} ${lastName.trim()} from ${company.trim()}. My phone is ${fullPhone} and email is ${email.trim()}. I'm reaching out about: ${message.trim()}`;

      // Start with a placeholder, AI will respond naturally
      setMessages([]);
      setLeadSubmitted(true);
      setIsTyping(true);

      try {
        const result = await sendChatMessage(introMsg, []);
        setMessages([
          {
            id: generateId(),
            role: 'ai',
            content: result.response,
            pattern: 'ai:welcome',
            timestamp: new Date(),
          },
        ]);
      } catch {
        // Fallback if API fails
        setMessages([
          {
            id: generateId(),
            role: 'ai',
            content: `Hi ${firstName.trim()}, welcome to LISUN! I've noted your details and our sales team will review your requirements. Feel free to ask me anything about our products, specs, or the ordering process. Is there anything else you'd like to know?`,
            pattern: 'ai:welcome',
            timestamp: new Date(),
          },
        ]);
      } finally {
        setIsTyping(false);
        // Start inactivity timer after initial greeting
        resetInactivityTimer();
      }
    } catch {
      setLeadError('Failed to submit. Please try again.');
    } finally {
      setLeadSending(false);
    }
  };

  const lastAiMessage = [...messages].reverse().find((m) => m.role === 'ai');
  const userHasSentMessage = messages.some((m) => m.role === 'user');

  const getShowAvatar = (index: number) => {
    if (index === 0) return true;
    const prev = messages[index - 1];
    const curr = messages[index];
    return prev.role !== curr.role;
  };

  return (
    <div className="flex flex-col h-full bg-white rounded-[16px] overflow-hidden">
      {/* ── Header ── */}
      <header className="flex-shrink-0 bg-[#0088cc] px-5 py-4 flex items-center justify-between">
        <div className="flex items-center gap-3">
          <div className="relative w-[42px] h-[42px] flex-shrink-0">
            <div className="w-full h-full rounded-full overflow-hidden">
              <img
                src={AGENT_AVATAR}
                alt="Support Agent"
                className="w-full h-full object-cover"
                onError={handleImgError}
              />
            </div>
            <span className="absolute -bottom-0.5 -right-0.5 w-3.5 h-3.5 bg-[#22c55e] border-[2.5px] border-[#0088cc] rounded-full" />
          </div>
          <div>
            <h2 className="text-white text-[16px] font-semibold leading-tight">
              LISUN Customer Support
            </h2>
            <p className="text-white/85 text-[12px] leading-tight">
              {isTyping ? 'Typing...' : "We're online and here to help!"}
            </p>
          </div>
        </div>
        <button
          onClick={onMinimize}
          className="text-white/90 hover:text-white transition-opacity p-1"
          aria-label="Minimize"
        >
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <line x1="5" y1="12" x2="19" y2="12" />
          </svg>
        </button>
      </header>

      {/* ── Body ── */}
      <div className="flex-1 min-h-0 bg-white" id="chatScrollBody">
        {!leadSubmitted ? (
          /* ── Pre-chat Lead Form ── */
          <div className="px-4 py-2">
            <div className="text-center mb-2">
              <h3 className="text-[14px] font-semibold text-[#1c1c1e] mb-0.5">Welcome to LISUN</h3>
              <p className="text-[11px] text-[#8e8e93]">
                Please fill in your details to start a conversation.
              </p>
            </div>

            <form onSubmit={handleLeadSubmit} className="space-y-1.5">
              <div className="flex gap-2">
                <div className="flex-1">
                  <label className="prechat-label">Last Name *</label>
                  <input
                    className="prechat-input"
                    placeholder="e.g. Smith"
                    value={leadForm.lastName}
                    onChange={(e) => updateLeadField('lastName', e.target.value)}
                    required
                  />
                </div>
                <div className="flex-1">
                  <label className="prechat-label">First Name *</label>
                  <input
                    className="prechat-input"
                    placeholder="e.g. John"
                    value={leadForm.firstName}
                    onChange={(e) => updateLeadField('firstName', e.target.value)}
                    required
                  />
                </div>
              </div>

              <div className="flex gap-2">
                <div className="flex-1">
                  <label className="prechat-label">Company *</label>
                  <input
                    className="prechat-input"
                    placeholder="Company name"
                    value={leadForm.company}
                    onChange={(e) => updateLeadField('company', e.target.value)}
                    required
                  />
                </div>
                <div className="flex-1 min-w-0">
                  <label className="prechat-label">Phone *</label>
                  <div className="prechat-input flex items-center">
                    <div className="relative flex items-center flex-shrink-0" ref={phoneDropdownRef}>
                      <button
                        type="button"
                        className="flex items-center gap-1 text-[13px] text-[#000] cursor-pointer hover:bg-black/5 p-0 border-0 bg-transparent"
                        onClick={() => setPhoneDropdownOpen(!phoneDropdownOpen)}
                      >
                        <img
                          src={`https://flagcdn.com/w20/${phoneCountryIso.toLowerCase()}.png`}
                          alt=""
                          className="w-[18px] h-[13px] object-cover rounded-sm flex-shrink-0"
                        />
                        <span className="whitespace-nowrap">{phoneCountry.code}</span>
                        <svg className="flex-shrink-0" width="10" height="6" viewBox="0 0 10 6" fill="none"><path d="M1 1l4 4 4-4" stroke="#8e8e93" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round"/></svg>
                      </button>
                      {phoneDropdownOpen && (
                        <div className="absolute top-full left-0 mt-1 bg-white border border-[#e5e5ea] rounded-[8px] shadow-lg z-[9999] max-h-[200px] overflow-y-auto min-w-[180px]">
                          {COUNTRY_CODES.map((c) => (
                            <button
                              key={c.iso}
                              type="button"
                              className="flex items-center gap-2 w-full px-3 py-2 text-[13px] text-[#000] hover:bg-[#f3f4f6] cursor-pointer whitespace-nowrap"
                              onClick={() => {
                                setPhoneCountryIso(c.iso);
                                setPhoneDropdownOpen(false);
                              }}
                            >
                              <img
                                src={`https://flagcdn.com/w20/${c.iso.toLowerCase()}.png`}
                                alt=""
                                className="w-[20px] h-[15px] object-cover rounded-sm flex-shrink-0"
                              />
                              <span>{c.name}</span>
                              <span className="text-[#8e8e93] ml-auto">{c.code}</span>
                            </button>
                          ))}
                        </div>
                      )}
                    </div>
                    <div className="w-px h-4 bg-[#e5e5ea] flex-shrink-0" />
                    <input
                      className="flex-1 min-w-0 bg-transparent text-[13px] text-[#000] outline-none placeholder:text-[#c7c7cc] m-0 p-0 border-0"
                      type="tel"
                      placeholder={phoneCountry.placeholder}
                      value={leadForm.phone}
                      onChange={(e) => updateLeadField('phone', e.target.value)}
                      required
                    />
                  </div>
                </div>
              </div>

              <div>
                <label className="prechat-label">Email *</label>
                <input
                  className="prechat-input"
                  type="email"
                  placeholder="you@company.com"
                  value={leadForm.email}
                  onChange={(e) => updateLeadField('email', e.target.value)}
                  required
                />
              </div>

              <div>
                <label className="prechat-label">Additional Info *</label>
                <textarea
                  className="prechat-input resize-none"
                  rows={2}
                  placeholder="Briefly describe your needs, product interest, or any questions..."
                  value={leadForm.message}
                  onChange={(e) => updateLeadField('message', e.target.value)}
                  required
                />
              </div>

              {leadError && (
                <p className="text-[12px] text-[#ef4444] text-center leading-none">{leadError}</p>
              )}

              <button
                type="submit"
                disabled={leadSending}
                className="w-full py-2 rounded-[10px] bg-[#0088cc] text-white text-[14px] font-semibold hover:bg-[#0076b3] disabled:opacity-50 transition-colors shadow-sm"
              >
                {leadSending ? 'Submitting...' : 'Start Conversation'}
              </button>
            </form>

            <p className="text-[9px] text-[#c7c7cc] text-center mt-2">
              LISUN ELECTRONICS (SHANGHAI) CO., LTD &middot; CIE Member &middot; ISO 9001
            </p>
          </div>
        ) : (
          /* ── Chat messages (existing) ── */
          <div ref={chatContainerRef} onScroll={handleChatScroll} className="flex flex-col h-full overflow-y-auto relative">
            {/* Date divider */}
            <div className="flex justify-center py-3">
              <span className="text-[11px] text-[#9ca3af] font-medium">
                Today
              </span>
            </div>

            <div className="space-y-0.5 pb-2">
              {messages.map((msg, i) => (
                <MessageBubble
                  key={msg.id}
                  msg={msg}
                  showAvatar={getShowAvatar(i)}
                />
              ))}

              {isTyping && <TypingIndicator />}
              <div ref={messagesEndRef} />
            </div>

            {/* Context-sensitive suggestions */}
            <ChatSuggestions
              botLastMessage={lastAiMessage?.content || ''}
              onSendMessage={sendMessage}
              onCloseChat={handleCloseChat}
              isTyping={isTyping}
              userHasSentMessage={userHasSentMessage}
              visible={true}
            />

            {/* Scroll-to-bottom button */}
            {showScrollBtn && (
              <button
                onClick={() => scrollToBottom(true)}
                className="absolute bottom-4 right-4 w-9 h-9 rounded-full bg-white border border-[#e5e5ea] shadow-md flex items-center justify-center hover:bg-[#f2f2f7] transition-colors z-10"
                aria-label="Scroll to bottom"
              >
                <svg width="16" height="16" viewBox="0 0 16 16" fill="none">
                  <path d="M4 6L8 10L12 6" stroke="#8e8e93" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round"/>
                </svg>
              </button>
            )}
          </div>
        )}
      </div>

      {/* ── Footer / Input ── */}
      {leadSubmitted && (
        <div className="flex-shrink-0 border-t border-[#e5e7eb] px-4 pt-3 pb-4">
        <form onSubmit={onSubmit} className="flex items-center gap-2 border border-[#d1d5db] rounded-[22px] px-3 py-1.5 focus-within:border-[#0088cc] transition-colors bg-white">
          {/* Input */}
          <input
            ref={inputRef}
            type="text"
            value={input}
            onChange={(e) => setInput(e.target.value)}
            placeholder="Tell us your inquiry"
            className="flex-1 text-[14px] text-[#1f2937] placeholder:text-[#9ca3af] bg-transparent outline-none py-1"
          />

          {/* Send button */}
          <button
            type="submit"
            disabled={isTyping}
            className="text-[#0088cc] hover:text-[#2563eb] transition-colors p-0.5 flex-shrink-0 disabled:opacity-50"
            aria-label="Send"
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" stroke="none">
              <path d="M1.946 9.315c-.522-.174-.527-.455.01-.634l19.087-6.362c.529-.176.832.12.684.638l-5.454 19.086c-.15.529-.455.547-.679.045L12 14l6-8-8 6-8.054-2.685z" />
            </svg>
          </button>
        </form>

        {/* Footer text */}
        <p className="text-[9px] text-[#c7c7cc] text-center mt-2">
          LISUN ELECTRONICS (SHANGHAI) CO., LTD &middot; CIE Member &middot; ISO 9001
        </p>
      </div>
      )}
    </div>
  );
}
