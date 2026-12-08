import { useState } from "react";

interface LeadFormData {
  name: string;
  email: string;
  company: string;
  country: string;
  productInterest: string;
  message: string;
}

interface Props {
  onSubmit: (data: LeadFormData) => Promise<void>;
  onDismiss: () => void;
}

const FIELD_STYLE =
  "w-full px-3 py-2 text-[14px] bg-white border border-[#e5e5ea] rounded-[10px] outline-none focus:border-[#0088cc] placeholder:text-[#c7c7cc] text-[#000] transition-colors";
const LABEL_STYLE = "text-[11px] text-[#8e8e93] font-medium mb-0.5 block";

export default function LeadForm({ onSubmit, onDismiss }: Props) {
  const [form, setForm] = useState<LeadFormData>({
    name: "",
    email: "",
    company: "",
    country: "",
    productInterest: "",
    message: "",
  });
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState(false);

  const update = (field: keyof LeadFormData, value: string) => {
    setForm((prev) => ({ ...prev, [field]: value }));
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.name.trim() || !form.email.trim() || sending) return;

    setSending(true);
    try {
      await onSubmit(form);
      setSent(true);
    } catch {
      setSending(false);
    }
  };

  if (sent) {
    return (
      <div className="px-5 pb-4 pt-1">
        <div className="bg-[#e8f5e9] rounded-[16px] px-4 py-3 text-center">
          <span className="text-[13px] text-[#2e7d32] font-medium">
            ✅ Submitted! Our sales team will reach out within 24 hours.
          </span>
        </div>
      </div>
    );
  }

  return (
    <div className="px-5 pb-4 pt-1">
      <div className="bg-[#f8f8f8] rounded-[16px] border border-[#e5e5ea] p-4">
        <p className="text-[13px] font-semibold text-[#000] mb-3">
          Quick Inquiry
        </p>

        <form onSubmit={handleSubmit} className="space-y-2.5">
          <div className="flex gap-2">
            <div className="flex-1">
              <span className={LABEL_STYLE}>Name *</span>
              <input
                className={FIELD_STYLE}
                placeholder="Your full name"
                value={form.name}
                onChange={(e) => update("name", e.target.value)}
                required
              />
            </div>
            <div className="flex-1">
              <span className={LABEL_STYLE}>Email *</span>
              <input
                className={FIELD_STYLE}
                type="email"
                placeholder="you@company.com"
                value={form.email}
                onChange={(e) => update("email", e.target.value)}
                required
              />
            </div>
          </div>

          <div className="flex gap-2">
            <div className="flex-1">
              <span className={LABEL_STYLE}>Company</span>
              <input
                className={FIELD_STYLE}
                placeholder="Company name"
                value={form.company}
                onChange={(e) => update("company", e.target.value)}
              />
            </div>
            <div className="flex-1">
              <span className={LABEL_STYLE}>Country</span>
              <input
                className={FIELD_STYLE}
                placeholder="Your country"
                value={form.country}
                onChange={(e) => update("country", e.target.value)}
              />
            </div>
          </div>

          <div>
            <span className={LABEL_STYLE}>Product Interest</span>
            <input
              className={FIELD_STYLE}
              placeholder="e.g. Goniophotometer, ESD Simulator"
              value={form.productInterest}
              onChange={(e) => update("productInterest", e.target.value)}
            />
          </div>

          <div>
            <span className={LABEL_STYLE}>Requirements / Message</span>
            <textarea
              className={FIELD_STYLE + " resize-none"}
              rows={2}
              placeholder="Briefly describe your needs..."
              value={form.message}
              onChange={(e) => update("message", e.target.value)}
            />
          </div>

          <div className="flex gap-2 pt-1">
            <button
              type="submit"
              disabled={sending || !form.name.trim() || !form.email.trim()}
              className="flex-1 py-2 rounded-[10px] bg-[#0088cc] text-white text-[14px] font-medium hover:bg-[#0076b3] disabled:opacity-50 transition-colors"
            >
              {sending ? "Sending..." : "Submit Inquiry"}
            </button>
            <button
              type="button"
              onClick={onDismiss}
              className="py-2 px-3 rounded-[10px] bg-transparent text-[#8e8e93] text-[13px] hover:bg-[#e5e5ea] transition-colors"
            >
              Dismiss
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
