export interface ChatMessage {
  id: string;
  role: 'user' | 'ai';
  content: string;
  pattern?: string;
  timestamp: Date;
}

export function generateId(): string {
  return Math.random().toString(36).substring(2, 11);
}
