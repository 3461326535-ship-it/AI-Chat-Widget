import { useState } from 'react';

interface SuggestionChip {
  id: string;
  label: string;
  message: string;
  variant?: 'chip' | 'primary';
}

interface SuggestionGroup {
  heading: string;
  chips: SuggestionChip[];
  inlineInput?: {
    placeholder: string;
    prefix: string;
  };
}

interface Props {
  botLastMessage: string;
  onSendMessage: (text: string) => void;
  onCloseChat: () => void;
  isTyping: boolean;
  userHasSentMessage: boolean;
  visible: boolean;
}

/* ── Intent detection ──
   Priority order: drill-down questions (company/country/email/name)
   suppress generic product-interest suggestions. */

function detectIntent(message: string): SuggestionGroup | null {
  // Collect which drill-down intents are present
  const asksForCompany = /\b(your company|company name|organization|firm|business)\b.*\?/i.test(message);
  const asksForCountry = /\b(your country|which country|located|where are you)\b.*\?/i.test(message);
  const asksForEmail   = /\b(your email|email address|e-?mail)\b.*\?/i.test(message);
  const asksForName    = /\b(your name|full name|may I know who|who am I|may I ask)/i.test(message);
  const isDrillingDown = asksForCompany || asksForCountry || asksForEmail || asksForName;

  // 1. Closing — bot is wrapping up (check first, overrides everything)
  if (/\b(24 hours|reach out within|have a great day|keep an eye|inbox|submitted)\b/i.test(message)) {
    return {
      heading: 'Ready to finish?',
      chips: [
        { id: 'close', label: '✓ Send my inquiry now', message: '__CLOSE_CHAT__', variant: 'primary' },
        { id: 'more', label: 'Ask another question', message: 'I have another question', variant: 'chip' },
      ],
    };
  }

  // 2. Company request — bot explicitly asking for company info
  if (asksForCompany) {
    return {
      heading: 'Your company',
      inlineInput: {
        placeholder: 'Company name',
        prefix: 'My company is',
      },
      chips: [
        { id: 'skip', label: 'Skip / Individual', message: 'I\'m an individual buyer', variant: 'chip' },
      ],
    };
  }

  // 3. Country request
  if (asksForCountry) {
    return {
      heading: 'Your country / region',
      chips: [
        { id: 'us', label: '🇺🇸 USA', message: 'I\'m from USA' },
        { id: 'de', label: '🇩🇪 Germany', message: 'I\'m from Germany' },
        { id: 'uk', label: '🇬🇧 UK', message: 'I\'m from UK' },
        { id: 'in', label: '🇮🇳 India', message: 'I\'m from India' },
        { id: 'uae', label: '🇦🇪 UAE', message: 'I\'m from UAE' },
        { id: 'sa', label: '🇸🇦 Saudi Arabia', message: 'I\'m from Saudi Arabia' },
        { id: 'br', label: '🇧🇷 Brazil', message: 'I\'m from Brazil' },
        { id: 'kr', label: '🇰🇷 South Korea', message: 'I\'m from South Korea' },
      ],
    };
  }

  // 4. Email request
  if (asksForEmail) {
    return {
      heading: 'Provide your contact info',
      inlineInput: {
        placeholder: 'you@company.com',
        prefix: 'My email is',
      },
      chips: [],
    };
  }

  // 5. Name request
  if (asksForName) {
    return {
      heading: 'Introduce yourself',
      inlineInput: {
        placeholder: 'Your full name',
        prefix: 'My name is',
      },
      chips: [],
    };
  }

  // 6. Product interest — only when bot is in catalog/discovery mode
  //    AND not already drilling down on company/country/email/name
  if (!isDrillingDown) {
    const isAskingProduct = /\b(which product|what product|product line|product categor|what kind|which categor)/i.test(message);
    const isInitialGreeting = /\b(how can I help|what brings you|may I know which|I can help you with)/i.test(message);
    if (isAskingProduct || isInitialGreeting) {
      return {
        heading: 'I\'m interested in...',
        chips: [
          { id: 'gonio', label: 'Goniophotometer', message: 'I\'m interested in Goniophotometers', variant: 'chip' },
          { id: 'sphere', label: 'Integrating Sphere', message: 'I\'m interested in Integrating Sphere Systems', variant: 'chip' },
          { id: 'emc', label: 'EMC / EMI', message: 'I\'m interested in EMC/EMI Test Equipment', variant: 'chip' },
          { id: 'env', label: 'Environmental', message: 'I\'m interested in Environmental Chambers', variant: 'chip' },
          { id: 'safety', label: 'Safety Tester', message: 'I\'m interested in Electrical Safety Testers', variant: 'chip' },
          { id: 'battery', label: 'Battery Tester', message: 'I\'m interested in Battery Testers', variant: 'chip' },
        ],
      };
    }
  }

  // 7. Generic — no suggestion matches
  return null;
}

/* ── Component ── */

export default function ChatSuggestions({
  botLastMessage,
  onSendMessage,
  onCloseChat,
  isTyping,
  userHasSentMessage,
  visible,
}: Props) {
  const [inlineValue, setInlineValue] = useState('');
  const [showInline, setShowInline] = useState(false);

  if (!visible || isTyping || !userHasSentMessage || !botLastMessage) return null;

  const intent = detectIntent(botLastMessage);
  if (!intent) return null;

  const handleChipClick = (chip: SuggestionChip) => {
    if (chip.message === '__CLOSE_CHAT__') {
      onCloseChat();
      return;
    }
    onSendMessage(chip.message);
  };

  const handleInlineSubmit = () => {
    if (!inlineValue.trim() || !intent.inlineInput) return;
    onSendMessage(`${intent.inlineInput.prefix} ${inlineValue.trim()}`);
    setInlineValue('');
    setShowInline(false);
  };

  return (
    <div className="px-5 pb-3 pt-1">
      <p className="text-[10px] text-[#8e8e93] mb-2 uppercase tracking-wide">
        {intent.heading}
      </p>

      {/* Inline input mode */}
      {intent.inlineInput && (
        <div className="space-y-2">
          {showInline ? (
            <div className="flex gap-2">
              <input
                className="flex-1 px-3 py-2 text-[14px] bg-white border border-[#0088cc] rounded-[12px] outline-none text-[#000] placeholder:text-[#c7c7cc]"
                placeholder={intent.inlineInput.placeholder}
                value={inlineValue}
                onChange={(e) => setInlineValue(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && handleInlineSubmit()}
                autoFocus
              />
              <button
                onClick={handleInlineSubmit}
                disabled={!inlineValue.trim()}
                className="px-4 py-2 rounded-[12px] bg-[#0088cc] text-white text-[13px] font-medium hover:bg-[#0076b3] disabled:opacity-50 transition-colors"
              >
                Send
              </button>
            </div>
          ) : (
            <button
              onClick={() => setShowInline(true)}
              className="px-4 py-2 rounded-full bg-[#0088cc] text-white text-[13px] font-medium hover:bg-[#0076b3] transition-colors"
            >
              {intent.inlineInput.prefix} ___
            </button>
          )}
        </div>
      )}

      {/* Chip buttons */}
      {intent.chips.length > 0 && (
        <div className="flex flex-wrap gap-2">
          {intent.chips.map((chip) => (
            <button
              key={chip.id}
              onClick={() => handleChipClick(chip)}
              className={`px-3.5 py-2 rounded-full text-[13px] transition-all duration-200 shadow-sm ${
                chip.variant === 'primary'
                  ? 'bg-[#0088cc] text-white hover:bg-[#0076b3]'
                  : 'bg-[#f2f2f7] border border-[#e5e5ea] text-[#0088cc] hover:bg-[#0088cc] hover:text-white hover:border-[#0088cc]'
              }`}
            >
              {chip.label}
            </button>
          ))}
        </div>
      )}
    </div>
  );
}
