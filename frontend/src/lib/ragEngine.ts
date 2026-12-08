/* ============================================================
   RAG (Retrieval-Augmented Generation) Skeleton for LISUN
   Phase: Skeleton / Mock stage — swap embedding & LLM APIs
          for production use
   ============================================================ */

import { processMessage } from './chatEngine';

/** ── 1. Document Chunks (LISUN product knowledge base) ──
 *  Replace this with real chunks from product manuals, FAQs,
 *  datasheets loaded from CMS or file system in production.
 */
export interface DocChunk {
  id: string;
  text: string;
  source: string;     // e.g. "LSG-1800B Manual"
  category: string;   // e.g. "Goniophotometer"
  embedding?: number[];
}

export const docChunks: DocChunk[] = [
  // ── LSG-1800B Goniophotometer ──
  {
    id: 'lsg-1800b-1',
    text: 'LSG-1800B High Precision Rotation Luminaire Goniophotometer. CIE-70, CIE-121, CIE S 025 compliant. Full automatic near-field and far-field distribution measurement.',
    source: 'LSG-1800B Datasheet',
    category: 'Goniophotometer',
  },
  {
    id: 'lsg-1800b-2',
    text: 'LSG-1800B measures: luminous intensity distribution curve, polar luminous intensity diagram, cone diagram, iso-candela diagram, luminaire efficiency, beam angle, glare (UGR).',
    source: 'LSG-1800B Datasheet',
    category: 'Goniophotometer',
  },
  {
    id: 'lsg-1800b-3',
    text: 'LSG-1800B exports IESNA-95 (.ies), EULUMDAT (.ldt), CIE 102, TM-14 format files. Compatible with Dialux, Relux, AGI32 lighting design software.',
    source: 'LSG-1800B Datasheet',
    category: 'Goniophotometer',
  },
  {
    id: 'lsg-1800b-4',
    text: 'LSG-1800B specifications: angular range 0 to 180 degrees, resolution 0.1 degree. Photometer: CLASS A (f1\' < 3%). Measuring distance: adjustable 3m to 30m.',
    source: 'LSG-1800B Manual',
    category: 'Goniophotometer',
  },
  {
    id: 'lsg-1800b-5',
    text: 'LSG-1800B uses a rotating mirror mechanism. The luminaire remains fixed while a mirror rotates around it, directing light to a photometer. This design is ideal for large or heavy luminaires.',
    source: 'LSG-1800B Manual',
    category: 'Goniophotometer',
  },

  // ── LSG-3000 ──
  {
    id: 'lsg-3000-1',
    text: 'LSG-3000 Moving Mirror Goniophotometer. Cost-effective solution for general lighting measurement. CIE-70 and CIE-121 compliant. Suitable for LED modules, downlights, panels.',
    source: 'LSG-3000 Datasheet',
    category: 'Goniophotometer',
  },
  {
    id: 'lsg-3000-2',
    text: 'LSG-3000 supports UGR (Unified Glare Rating) calculation for indoor lighting compliance per CIE 117. Exports IES and LDT files.',
    source: 'LSG-3000 Datasheet',
    category: 'Goniophotometer',
  },

  // ── LPCE-2 Integrating Sphere ──
  {
    id: 'lpce-2-1',
    text: 'LPCE-2 High Precision Spectroradiometer Integrating Sphere System. CCD detector, CIE 127:2007 and LM-79 compliant. Test speed: 1-5 seconds per sample.',
    source: 'LPCE-2 Datasheet',
    category: 'Integrating Sphere',
  },
  {
    id: 'lpce-2-2',
    text: 'LPCE-2 measures: CCT (Correlated Color Temperature), CRI/Ra (Color Rendering Index), chromaticity coordinates (x,y), peak wavelength, dominant wavelength, luminous flux, luminous efficiency.',
    source: 'LPCE-2 Datasheet',
    category: 'Integrating Sphere',
  },
  {
    id: 'lpce-2-3',
    text: 'LPCE-2 sphere sizes available: 0.3m, 0.5m, 1.0m, 1.5m, 2.0m diameter. Larger spheres for measuring high-power lamps and luminaires.',
    source: 'LPCE-2 Manual',
    category: 'Integrating Sphere',
  },

  // ── EMI-9KB ──
  {
    id: 'emi-9kb-1',
    text: 'EMI-9KB EMI Test Receiver System. Frequency range: 9kHz to 300MHz (extendable to 1GHz or 3GHz with options). Full CISPR 16-1-1 compliant.',
    source: 'EMI-9KB Datasheet',
    category: 'EMC Testing',
  },
  {
    id: 'emi-9kb-2',
    text: 'EMI-9KB supports CISPR 11 (ISM), CISPR 13 (broadcast), CISPR 14 (household appliances), CISPR 15 (lighting) conducted emission testing. Quasi-peak, peak, and average detectors included.',
    source: 'EMI-9KB Manual',
    category: 'EMC Testing',
  },
  {
    id: 'emi-9kb-3',
    text: 'EMI-9KB includes EMI Windows software for pre-scan, final measurement, limit line comparison, and report generation. Remote control via USB and Ethernet.',
    source: 'EMI-9KB Manual',
    category: 'EMC Testing',
  },

  // ── ESD Simulator ──
  {
    id: 'esd-1',
    text: 'LISUN ESD Simulator (Electrostatic Discharge). Output voltage up to 30kV. Contact discharge and air discharge modes. IEC 61000-4-2 compliant.',
    source: 'ESD Datasheet',
    category: 'EMC Testing',
  },

  // ── Environmental Chambers ──
  {
    id: 'env-1',
    text: 'LISUN Temperature and Humidity Chambers. Temperature range: -70C to +150C. Humidity: 20% to 98% RH. Available capacities: 50L, 100L, 225L, 500L, 1000L.',
    source: 'Environmental Catalog',
    category: 'Environmental',
  },
  {
    id: 'env-2',
    text: 'LISUN Salt Spray Test Chamber conforms to ASTM B117 and ISO 9227. Chamber dimensions: 600x450x400mm. Power: 1Phase/220V, 2KW.',
    source: 'Environmental Catalog',
    category: 'Environmental',
  },
  {
    id: 'env-3',
    text: 'LISUN AC-3M Anechoic Chamber. Fully anechoic or semi-anechoic configurations available for EMC pre-compliance and full-compliance testing. Frequency range: 30MHz to 18GHz (expandable). Compliant with CISPR 16 and IEC 61000-4-3 standards. Chamber sizes: 3m, 5m, 10m available.',
    source: 'Environmental Catalog',
    category: 'Environmental',
  },

  // ── Battery Testers ──
  {
    id: 'battery-1',
    text: 'LS556X Series Battery Tester. Resistance resolution: 0.1 micro-ohm. Voltage resolution: 10 micro-volts. Supports NCM, NCA, LFP, NiMH, solid-state battery types.',
    source: 'LS556X Datasheet',
    category: 'Battery Tester',
  },
  {
    id: 'battery-2',
    text: 'LS556X voltage range covers 48V mild hybrid to 700V+ high voltage EV battery platforms. Applications: cell grading, BMS validation, micro-short detection, EIS impedance measurement.',
    source: 'LS556X Datasheet',
    category: 'Battery Tester',
  },

  // ── Safety Testers ──
  {
    id: 'safety-1',
    text: 'LS9955 Automatic Safety Test System performs Hipot/Withstand Voltage, Insulation Resistance, Ground Continuity, and Touch Current tests. Compliant with IEC 60335 and IEC 60598.',
    source: 'LS9955 Datasheet',
    category: 'Safety Tester',
  },
  {
    id: 'safety-2',
    text: 'ZRS-3H Glow Wire Test Apparatus conforms to IEC 60695-2-10. Glow wire temperature range: 50C to 960C. Used for assessing material flammability of electrical products.',
    source: 'ZRS-3H Datasheet',
    category: 'Safety Tester',
  },

  // ── Company info ──
  {
    id: 'company-1',
    text: 'LISUN Electronics (Shanghai) Co., Ltd was founded in 2003. Headquartered in Shanghai Jiading District. CIE member, ISO 9001 certified, ISO 17025 accredited.',
    source: 'Company Profile',
    category: 'Company',
  },
  {
    id: 'company-2',
    text: 'LISUN products are exported to over 150 countries. Trusted clients include UL, SGS, TUV, Intertek, NIST, NIM, UNDP, Philips, OSRAM, GE, Sharp, SONY.',
    source: 'Company Profile',
    category: 'Company',
  },
];

/** ── 2. Mock Embedding Generator ──
 *  PRODUCTION: Replace with OpenAI API call:
 *    const res = await openai.embeddings.create({
 *      model: 'text-embedding-3-small',
 *      input: text
 *    });
 *    return res.data[0].embedding;  // 1536-dim
 *
 *  For now, we use a deterministic hash-based mock so that
 *  similar texts get somewhat similar (not random) vectors.
 */
function hashString(str: string): number {
  let h = 0;
  for (let i = 0; i < str.length; i++) {
    h = ((h << 5) - h + str.charCodeAt(i)) | 0;
  }
  return Math.abs(h);
}

export async function generateEmbedding(text: string): Promise<number[]> {
  // MOCK: deterministic pseudo-embedding (128-dim)
  // Replace with real OpenAI/Ollama embedding in production
  const DIM = 128;
  const vec: number[] = new Array(DIM).fill(0);
  const seed = hashString(text.toLowerCase().trim());

  for (let d = 0; d < DIM; d++) {
    const v = Math.sin(seed * (d + 1) * 0.127) * Math.cos(seed * (d + 1) * 0.371);
    vec[d] = v;
  }

  // Normalize
  const mag = Math.sqrt(vec.reduce((s, v) => s + v * v, 0));
  if (mag > 0) {
    for (let i = 0; i < DIM; i++) vec[i] /= mag;
  }

  return vec;
}

/** ── 3. Vector Search (in-memory cosine similarity) ──
 *  PRODUCTION: Replace with Pinecone / Qdrant / pgvector query
 */
function cosineSimilarity(a: number[], b: number[]): number {
  let dot = 0;
  for (let i = 0; i < a.length; i++) dot += a[i] * b[i];
  return dot; // Already normalized
}

export async function searchDocs(
  queryEmbedding: number[],
  topK: number = 3,
  minScore: number = 0.3
): Promise<Array<DocChunk & { score: number }>> {
  // Lazy-load embeddings on first search
  if (!docChunks[0].embedding) {
    for (const chunk of docChunks) {
      chunk.embedding = await generateEmbedding(chunk.text);
    }
  }

  const results = docChunks
    .map((d) => ({
      ...d,
      score: cosineSimilarity(queryEmbedding, d.embedding!),
    }))
    .filter((d) => d.score >= minScore)
    .sort((a, b) => b.score - a.score)
    .slice(0, topK);

  return results;
}

/** ── 4. RAG Answer Generator ──
 *  PRODUCTION: Replace with real LLM API call (GPT-4o / Claude):
 *    const completion = await openai.chat.completions.create({
 *      model: 'gpt-4o-mini',
 *      messages: [{ role: 'user', content: prompt }],
 *      temperature: 0.3,
 *    });
 *    return { answer: completion.choices[0].message.content, ... };
 *
 *  MOCK: returns the top chunk text directly, formatted nicely
 */
export interface RAGResult {
  answer: string;
  sources: Array<{ id: string; text: string; source: string; score: number }>;
}

export async function generateRAGAnswer(query: string): Promise<RAGResult> {
  const qEmbed = await generateEmbedding(query);
  const chunks = await searchDocs(qEmbed, 3, 0.2);

  if (chunks.length === 0) {
    return {
      answer:
        "I could not find specific information about that in our product database. " +
        "Let me connect you with our sales team who can provide a detailed answer.\n\n" +
        "Please leave your email and our specialist will respond within 24 hours.",
      sources: [],
    };
  }

  // MOCK: assemble answer from top chunks
  // PRODUCTION: send chunks + query to LLM
  const context = chunks.map((c, i) => `${i + 1}. ${c.text}`).join('\n');

  const answer = `Based on our product database:\n\n${context}\n\nFor more detailed technical specifications or a tailored quotation, please contact our sales team at Sales@Lisungroup.com — they will reply within 24 hours.`;

  return {
    answer,
    sources: chunks.map((c) => ({
      id: c.id,
      text: c.text,
      source: c.source,
      score: c.score,
    })),
  };
}

/** ── 5. Hybrid Router: Regex + RAG ──
 *  Strategy:
 *  - Greetings, pricing, contact → Regex (fast, controlled)
 *  - Specific technical questions → RAG (detailed, knowledge-based)
 */
export interface HybridResult {
  response: string;
  source: 'regex' | 'rag' | 'fallback';
  patternName?: string;
  ragSources?: Array<{ id: string; text: string; source: string; score: number }>;
}

export async function processHybridMessage(input: string): Promise<HybridResult> {
  const trimmed = input.trim();
  if (!trimmed) {
    return { response: 'Please enter your question.', source: 'fallback' };
  }

  // Phase 1: Route to RAG for deep technical questions (specific model names, specs)
  const technicalPatterns = [
    /(lsg-1800|lsg-3000|lsg-5000|lpce-2|lpce-3|lms-6000|emi-9k|ls9955|ls9956|ls556|zrs-3|wt2080)/i,
    /(specification|spec|dimension|weight|power|voltage|frequency|range|accuracy|resolution|wavelength|angle|temperature)/i,
    /(what is|what does|how does|how do|difference between|compare|vs|versus|which one|which model)/i,
  ];

  const needsRAG = technicalPatterns.some((p) => p.test(trimmed));

  if (needsRAG) {
    const ragResult = await generateRAGAnswer(trimmed);
    return {
      response: ragResult.answer,
      source: 'rag',
      ragSources: ragResult.sources,
    };
  }

  // Phase 2: Regex engine for intent-based + guided responses
  const regexResult = processMessage(trimmed);

  return {
    response: regexResult.response,
    source: 'regex',
    patternName: regexResult.patternName,
  };
}
