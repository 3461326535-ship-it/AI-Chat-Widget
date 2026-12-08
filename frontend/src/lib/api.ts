/**
 * API Client for LISUN AI backend
 */

// Configurable API base from WordPress or standalone
declare global {
  interface Window {
    LISUN_CHAT_CONFIG?: {
      apiUrl?: string;
      primaryColor?: string;
      logoUrl?: string;
      proactiveDelay?: number;
      proactiveMessage?: string;
      chunkDelayBase?: number;
      chunkDelayPerChar?: number;
      chunkDelayMax?: number;
      [key: string]: unknown;
    };
  }
}

function apiUrl(path: string): string {
  const base = window.LISUN_CHAT_CONFIG?.apiUrl || '/api';
  return `${base}${path}`;
}

export interface ChatSource {
  code: string;
  nameEn: string;
  nameCn: string;
  categoryName: string;
  score: number;
}

export interface ChatResponse {
  response: string;
  source: "deepseek" | "fallback";
  sources: ChatSource[];
}

export interface HistoryMessage {
  role: "user" | "ai";
  content: string;
}

export async function sendChatMessage(
  message: string,
  history: HistoryMessage[] = []
): Promise<ChatResponse> {
  const res = await fetch(apiUrl("/chat"), {
    method: "POST",
    credentials: "include",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ message, history }),
  });

  if (!res.ok) {
    throw new Error(`API error: ${res.status}`);
  }

  return res.json();
}

export interface LeadFormData {
  lastName: string;
  firstName: string;
  company: string;
  phone: string;
  email: string;
  message: string;
}

export interface LeadResponse {
  ok: boolean;
  response: string;
}

export async function submitLeadForm(data: LeadFormData): Promise<LeadResponse> {
  const res = await fetch(apiUrl("/lead"), {
    method: "POST",
    credentials: "include",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(data),
  });

  if (!res.ok) {
    throw new Error(`Lead API error: ${res.status}`);
  }

  return res.json();
}

export async function closeChatSession(): Promise<{ ok: boolean; response: string }> {
  const res = await fetch(apiUrl("/chat/close"), {
    method: "POST",
    credentials: "include",
    headers: { "Content-Type": "application/json" },
  });

  if (!res.ok) {
    throw new Error(`Close API error: ${res.status}`);
  }

  return res.json();
}
