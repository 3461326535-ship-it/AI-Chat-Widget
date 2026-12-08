export interface ChatMessage {
  id: string;
  role: 'user' | 'ai';
  content: string;
  pattern?: string;
  timestamp: Date;
}

interface QAPattern {
  name: string;
  pattern: RegExp;
  response: string | ((match: RegExpMatchArray) => string);
  priority: number;
}

/* ============================================================
   LISUN ELECTRONICS (SHANGHAI) CO., LTD
   B2B Inquiry & Lead Capture AI Chatbot
   Target: Overseas Market / English-speaking B2B buyers
   ============================================================

   DESIGN PRINCIPLES:
   - NEVER disclose exact pricing publicly
   - ALWAYS guide toward inquiry form / contact sales
   - Emphasize: "Our sales team will contact you within 24h"
   - Collect: Name, Company, Email, Product Interest, Quantity, Country
   - Orders are processed via CMS — no online checkout
*/

const qaPatterns: QAPattern[] = [

  /* ── 1. Products Catalog ── */
  {
    name: 'products_catalog',
    pattern: /(product|catalog|instrument|equipment|device|tester|range|series|what do you|what are|offer|have|solution)/i,
    response:
      'Hi! LISUN specializes in lighting and electrical test instruments for over 20 years. Our main product lines include:\n\n**Photometric & Color Measurement**\n• Goniophotometers: LSG-1800B, LSG-3000, LSG-5000\n• Integrating Sphere Systems: LPCE-2, LPCE-3\n• Spectroradiometers: LMS-6000\n• Flicker Meters: LMF-2000\n\n**EMC / EMI Testing**\n• EMI Test Receivers: EMI-9KB / EMI-9KA\n• ESD Simulators\n• Surge Generators\n\n**Environmental Testing**\n• Temperature / Humidity Chambers\n• Salt Spray Test Chambers\n• IP Waterproof & Dustproof Testers\n\n**Electrical Safety**\n• Automatic Safety Test Systems: LS9955 / LS9956\n• Ground Resistance / Hipot Testers\n\n**Others**\n• Battery Testers: LS556X Series\n• LED Driver / Power Supply Testers\n• Plug & Switch Life Testers\n\nMay I know which product line you are interested in? Our sales team can prepare a tailored solution for you.',
    priority: 1,
  },

  /* ── 2. Goniophotometer ── */
  {
    name: 'product_goniophotometer',
    pattern: /(goniophotometer|LSG|intensity distribution|photometry|IES file|LDT|beam angle|UGR|glare| luminous intensity)/i,
    response:
      'Our Goniophotometer series — the flagship of LISUN:\n\n**LSG-1800B** (High-Precision Rotating Mirror Type)\n• Compliant with CIE-70, CIE-121\n• Measures: luminous intensity distribution, beam angle, luminous flux, isolux curves\n• Exports: IESNA (.ies), EULUMDAT (.ldt), CIE format\n• Compatible with Dialux, Relux, AGI32\n\n**LSG-3000** (Moving Mirror Type)\n• Cost-effective solution for general lighting\n• UGR glare calculation supported\n\n**LSG-5000** (CCD Imaging Goniophotometer)\n• CCD detector array — ultra-fast near-field measurement\n\nAll models include professional analysis software with lifetime free upgrades.\n\nTo receive a personalized quote and technical brochure, please share:\n→ Your company name & country\n→ Application (LED, automotive, street lighting, etc.)',
    priority: 2,
  },

  /* ── 3. Integrating Sphere / Spectroradiometer ── */
  {
    name: 'product_integrating_sphere',
    pattern: /(integrating sphere|spectroradiometer|LPCE|colorimetry|CCT|CRI|Ra|spectrum|lumen|flux|color temperature|chromaticity|TM-30)/i,
    response:
      'LISUN Integrating Sphere & Spectroradiometer systems:\n\n**LPCE-2** (High-Precision Spectroradiometer System)\n• High-sensitivity CCD detector, ms-level test speed\n• Measures: CCT, CRI/Ra, chromaticity coordinates, peak wavelength, luminous flux\n• Compliant with CIE 127:2007, LM-79\n\n**LPCE-3** (Compact Integrating Sphere)\n• For small-size LEDs, SMD devices\n• Ideal for R&D and production line QC\n\n**LMS-6000** (Portable CCD Spectroradiometer)\n• Handheld, on-site measurement\n• USB / Ethernet interface, remote control supported\n\nProfessional analysis software included — export to CSV, Excel, PDF.\n\nWould you like a technical comparison sheet? Just let us know your target application.',
    priority: 2,
  },

  /* ── 4. EMC / EMI Testing ── */
  {
    name: 'product_emc',
    pattern: /(EMC|EMI|electromagnetic|compatibility|interference|conducted|radiated|immunity|susceptibility|ESD|surge|harmonics|flicker)/i,
    response:
      'LISUN EMC / EMI Test Equipment — full pre-compliance solutions:\n\n**EMI-9KB** (EMI Test Receiver System)\n• Frequency: 9kHz ~ 300MHz (extendable to 3GHz)\n• Conducted & radiated emission pre-testing\n• Compliant with CISPR 16-1-1, CISPR 11/13/14/15\n\n**ESD Simulator**\n• Up to 30kV contact / air discharge\n• IEC 61000-4-2 compliant\n\n**Surge Generator**\n• IEC 61000-4-5, combination wave 1.2/50μs + 8/20μs\n\n**Dips & Interrupts / Ring Wave Generators** also available.\n\nWe provide complete EMC lab construction consulting.\n\nTo get a tailored EMC lab proposal, please tell us:\n→ Your product category (lighting, medical, household, etc.)\n→ Target markets (EU, US, etc.) — this determines the test standards needed',
    priority: 2,
  },

  /* ── 5. Environmental Chambers ── */
  {
    name: 'product_environmental',
    pattern: /(environmental|chamber|salt spray|temperature|humidity|IP test|waterproof|dustproof|dust|rain|corrosion|aging|thermal shock)/i,
    response:
      'LISUN Environmental & Reliability Testing Equipment:\n\n**Temperature & Humidity Chambers**\n• Range: -70°C ~ +150°C, 20% ~ 98% RH\n• Capacity: 50L / 100L / 225L / 500L / 1000L\n\n**Salt Spray Test Chambers**\n• Standards: ASTM B117, ISO 9227\n\n**IP Waterproof & Dustproof Testers**\n• IPX1 ~ IPX8 full range waterproof\n• IP5X ~ IP6X dustproof\n\n**AC-3M Anechoic Chamber**\n• Fully anechoic / semi-anechoic configurations\n• Frequency: 30MHz ~ 18GHz, expandable\n• Standards: CISPR 16, IEC 61000-4-3\n• Sizes: 3m, 5m, 10m available\n\n**Glow Wire Tester (ZRS-3H)**\n• IEC 60695-2-10\n\nTell us your sample dimensions and target standards — we will recommend the right model and provide a quote.',
    priority: 2,
  },
  {
    name: 'product_anechoic',
    pattern: /(anechoic|radio frequency|RF chamber|shielded room|shielded enclosure|shielding effectiveness|site VSWR|NSA|FU|fully anechoic|semi-?anechoic)/i,
    response:
      'LISUN **AC-3M Anechoic Chamber** — designed for EMC pre-compliance and full-compliance testing:\n\n**Configuration Options**\n• Fully Anechoic Chamber (FAC): absorbers on all 6 surfaces\n• Semi-Anechoic Chamber (SAC): absorbers on walls + ceiling, reflective floor\n\n**Key Specifications**\n• Frequency range: 30MHz ~ 18GHz (expandable to 40GHz)\n• Chamber sizes: 3m, 5m, 10m (custom sizes available)\n• Standards: CISPR 16-1-4, IEC 61000-4-3, ANSI C63.4\n• Shielding effectiveness: >100dB @ 10kHz ~ 18GHz\n• Absorber material: hybrid ferrite tile + polystyrene composite\n\n**Applications**\n• Radiated emission testing (RE)\n• Radiated immunity testing (RI)\n• Site VSWR validation\n• NSA (Normalized Site Attenuation) measurements\n\n**Complementary Equipment**\n• EMI-9KB EMI Receiver\n• RF Power Amplifiers (LS-PA series)\n• Antenna kits (biconical, log-periodic, horn)\n\nOur engineering team provides complete turnkey solutions including chamber construction, absorber installation, and system integration.\n\nTo receive a tailored AC-3M proposal, please share:\n→ Required chamber size (3m / 5m / 10m)\n→ Target frequency range\n→ Your company name & country',
    priority: 2,
  },

  /* ── 6. Battery Testers ── */
  {
    name: 'product_battery_tester',
    pattern: /(battery|cell|pack|BMS|LS556X|internal resistance|impedance|LiFePO4|NCM|lithium|cycle|charge|discharge|C-rate|SOH|SOC|formation|grading)/i,
    response:
      'LISUN LS556X Series Battery Testers — designed for EV & energy storage battery R&D and production:\n\n• Resistance resolution: 0.1μΩ\n• Voltage resolution: 10μV\n• Supports: NCM/NCA, LFP, NiMH, solid-state cells\n• Voltage range: 48V mild hybrid to 700V+ high-voltage platforms\n\nKey Applications:\n• Cell sorting & grading on production lines\n• BMS algorithm validation & simulation\n• Micro-short & electrode degradation early detection\n• High-resolution EIS impedance data acquisition\n\nAlso available: Battery simulation sources, charge/discharge cyclers.\n\nPlease share your battery type and test requirements so our engineers can propose the optimal configuration.',
    priority: 2,
  },

  /* ── 7. Electrical Safety Testers ── */
  {
    name: 'product_safety',
    pattern: /(safety|ground|hipot|withstand voltage|insulation|leakage|touch current|earth|bond|flash|glow wire|ballast|LED driver|power supply test)/i,
    response:
      'LISUN Electrical Safety Test Equipment:\n\n**LS9955 / LS9956** (Automatic Safety Test System)\n• Hipot / Withstand Voltage Test\n• Insulation Resistance Test\n• Ground / Earth Continuity Test\n• Touch / Leakage Current Test\n• Standards: IEC 60335, IEC 60598, GB 7000\n\n**WT2080** (LED Driver / Power Supply Tester)\n• Input / output characteristics, power factor, harmonics\n\n**ZRS-3H** (Glow Wire Tester)\n• IEC 60695-2-10, material flammability assessment\n\nNeed a complete safety lab setup? Let us know your product types and target certification markets — we will configure a solution.',
    priority: 2,
  },

  /* ── 8. PRICING — DO NOT disclose, guide to inquiry ── */
  {
    name: 'pricing',
    pattern: /(price|cost|how much|quote|quotation|budget|MOQ|minimum order|discount|cheaper|best price|unit price|FOB|CIF)/i,
    response:
      'Thank you for your interest in LISUN products!\n\nAs our pricing varies based on configuration, quantity, destination, and optional services, we do not publish a public price list.\n\n**To receive a tailored quotation, please provide:**\n\n1. **Product model(s)** you are interested in\n2. **Quantity** (units)\n3. **Your company name**\n4. **Shipping destination** (country/city)\n5. **Your email** — our sales team will reach out within 24 hours\n\nOur sales specialists will prepare a detailed proposal including:\n→ Equipment specifications & configuration\n→ Official FOB Shanghai / CIF quotation\n→ Lead time & shipping schedule\n→ Warranty & after-sales service terms\n→ Optional: on-site installation & training\n\nAll orders are processed through our **CMS (Customer Management System)** — our sales team will guide you through every step.\n\nWould you like to share your requirements now?',
    priority: 3,
  },

  /* ── 9. Standards & Certifications ── */
  {
    name: 'standards_certification',
    pattern: /(standard|certification|CE|ISO|CIE|IEC|RoHS|NIST|EN|GB|LM-79|LM-80|TM-21|TM-30|calibration|traceable|accredited)/i,
    response:
      'LISUN is committed to international standards and measurement traceability:\n\n**Company Certifications:**\n• ISO 9001:2015 Quality Management System\n• ISO 17025 Laboratory Accreditation\n• CIE (International Commission on Illumination) Full Member\n\n**Product Certifications:**\n• CE Marking (EU market access)\n• RoHS Compliance\n\n**Design Standards (all instruments designed to comply with):**\n• CIE 15:2004, CIE 127:2007, CIE-70, CIE-121, CIE S 025\n• IESNA LM-79, LM-80, TM-21, TM-30\n• IEC 61000 series (EMC), IEC 60598, IEC 62471\n• CISPR 16, CISPR 11/13/14/15\n\nAll instruments are verified by third-party laboratories. Calibration certificates traceable to NIST / NIM are available upon request.\n\nNeed specific standard compliance confirmation? Tell us your target market (EU, US, Middle East, etc.) and we will advise.',
    priority: 4,
  },

  /* ── 10. Delivery & Shipping ── */
  {
    name: 'delivery_shipping',
    pattern: /(delivery|shipping|lead time|how long|ship|transport|freight|by sea|by air|express|DHL|FedEx|UPS|ETA|port|customs|clearance)/i,
    response:
      'LISUN Delivery & Logistics Information:\n\n**Lead Time:**\n• Sample / demo unit: 3 working days\n• Small batch (1-5 units): 7-15 working days\n• Bulk order (5+ units): 15-25 working days\n• Custom orders: subject to technical evaluation\n\n**Shipping Options:**\n• Express: DHL / FedEx / UPS (3-7 days worldwide)\n• Air freight (5-10 days)\n• Sea freight (15-40 days depending on destination)\n• Customer-specified forwarder also accepted\n\n**Packaging:**\n• Professional shock-proof wooden crate\n• Includes calibration certificate, user manual, software\n• Export-standard packing list & commercial invoice\n\n**Ports:** Shanghai (default) / Shenzhen / Ningbo\n\nTo get a shipping cost estimate, please provide your delivery address (country + city).',
    priority: 5,
  },

  /* ── 11. After-sales, Warranty & Support ── */
  {
    name: 'after_sales_warranty',
    pattern: /(warranty|service|support|repair|maintenance|calibration|calibrate|technical|training|manual|troubleshoot|spare part)/i,
    response:
      'LISUN Comprehensive After-Sales Support:\n\n**Warranty:**\n• Standard: 12 months from shipment date\n• Coverage: free repair for non-human-caused hardware failures\n• Extended warranty: 2-year / 3-year plans available\n\n**Technical Support:**\n• Remote support via email / phone / video call (Mon-Fri, 9:00-18:00 CST)\n• Operation training: free video training + optional on-site training (fee-based)\n• Software updates: lifetime free upgrades\n\n**Calibration Services:**\n• Annual calibration recommended\n• NIST / NIM traceable calibration certificates\n• On-site calibration available (fee-based)\n\n**Spare Parts:**\n• Common spare parts in stock\n• Global express delivery\n\nSupport contact:\n• Email: Sales@Lisungroup.com\n• Phone: +86(21) 5108-3341',
    priority: 6,
  },

  /* ── 12. Customization & OEM ── */
  {
    name: 'customization_oem',
    pattern: /(custom|OEM|ODM|special|specific|requirement|modify|adaptation|non-standard|private label|branding|integration|automation|MES)/i,
    response:
      'LISUN welcomes customization and OEM partnerships:\n\n**Customization Capabilities:**\n• Software: report templates, UI languages (EN/CN/RU/ES/DE), data interface\n• Hardware: fixture design, connector adaptation, test range adjustment\n• System integration: multi-line data aggregation, MES / ERP connection\n• Private labeling / neutral branding available\n\n**OEM Process:**\n1. Submit your requirements document\n2. LISUN engineers evaluate feasibility & propose a solution\n3. Confirm proposal & quotation\n4. Development / production (typically 4-8 weeks)\n5. Acceptance testing & delivery\n\nTo discuss your customization needs, please describe your requirements and our engineering team will follow up promptly.',
    priority: 7,
  },

  /* ── 13. Sample / Demo / Factory Visit ── */
  {
    name: 'sample_policy',
    pattern: /(sample|demo|demonstration|evaluation|eval|test|try|visit|factory|showroom|tour|see in person)/i,
    response:
      'LISUN Sample & Demonstration Policy:\n\n**Paid Sample Testing:**\n• Select products available for paid sample evaluation\n• Sample fee can be credited toward your formal order\n• Shipment within 3 working days after payment confirmation\n\n**On-site Demo (for large equipment):**\n• Goniophotometers, integrating sphere systems, EMC systems — on-site demo available\n• LISUN showroom & certified lab at Shanghai HQ\n• Welcome to visit: 113-114, Bldg 1, Nanxiang Zhide Park, Jiading District, Shanghai\n\n**To schedule a demo or visit, please provide:**\n→ Your company name & website\n→ Product(s) you want to see\n→ Preferred date range\n\nOur team will confirm the appointment and prepare a live demonstration.',
    priority: 8,
  },

  /* ── 14. Payment Terms ── */
  {
    name: 'payment_terms',
    pattern: /(payment|pay|TT|wire transfer|L\/C|letter of credit|credit card|PayPal|Alibaba|Trade Assurance|terms|deposit|down payment|installment)/i,
    response:
      'LISUN Accepted Payment Methods:\n\n**Standard Terms:**\n• T/T (Wire Transfer): 30% deposit, 70% balance before shipment\n• L/C at Sight: available for large orders\n\n**Also Accepted:**\n• Alibaba Trade Assurance (secure online order)\n• Western Union (small orders)\n\n**Credit Terms:**\n• First-time orders: deposit required\n• Long-term partners: Net 30 / Net 60 available upon credit evaluation\n\nAll transactions are processed through our **CMS system** — our sales team will send you a formal proforma invoice with full payment instructions.\n\nNeed a specific payment arrangement? Let our sales team know.',
    priority: 9,
  },

  /* ── 15. About LISUN ── */
  {
    name: 'company_intro',
    pattern: /(company|about|who|background|history|profile|established|founded|LISUN|Lisun|力汕|years)/i,
    response:
      'Welcome to LISUN!\n\n**LISUN ELECTRONICS (SHANGHAI) CO., LTD**\n• Founded: 2003 (by LISUN GROUP)\n• HQ: Shanghai Jiading District, China\n• Type: Manufacturer & Exporter\n• Staff: 100-200 people\n• Annual Revenue: USD 5M-10M\n\n**Global Presence:**\n• Shanghai HQ (R&D, Manufacturing, Showroom)\n• Sales offices: Hong Kong, Russia, India, Korea\n• Products exported to 150+ countries\n\n**Key Credentials:**\n• CIE (International Commission on Illumination) Full Member\n• ISO 9001:2015 Certified\n• ISO 17025 Accredited\n• CE / RoHS Certified Products\n\n**Trusted By:**\nUL, SGS, NIST, NIM, UNDP, Philips, OSRAM, GE, Sharp, SONY, and 150+ country clients\n\n**Mission:**\n"Right Product, Right Price and Right Service"\n\nWebsite: www.lisungroup.com',
    priority: 10,
  },

  /* ── 16. Contact Information ── */
  {
    name: 'contact_info',
    pattern: /(contact|email|phone|address|reach|WhatsApp|WeChat|Skype|sales|purchase|buy|inquiry|RFQ|get in touch|how to order)/i,
    response:
      'Here is how to reach LISUN:\n\n**Headquarters**\n113-114, Building 1, Nanxiang Zhide Industrial Park\nJiading District, Shanghai 201802, China\n\n**Sales Department**\n• Phone: +86(21) 5108-3341\n• Fax: +86(21) 5108-3342\n• Email: Sales@Lisungroup.com\n• WhatsApp: +86 138 1866 3384\n• Contact: Rachel He / Tracy Yu\n\n**Regional Offices:**\n• Hong Kong: +852 6885-2050\n• India, Russia, Korea: local sales & service available\n\n**Website:** www.lisungroup.com\n\nWorking Hours: Mon-Fri, 9:00-18:00 (Beijing Time)\nAfter-hours inquiries will be replied within 24 hours.\n\nPrefer to receive a callback? Just leave your name, company, and phone number — we will call you!',
    priority: 11,
  },

  /* ── 17. Applications & Industries ── */
  {
    name: 'applications',
    pattern: /(application|industry|customer|client|field|use case|lighting|LED|automotive|laboratory|lab|third party|certification body|research|university)/i,
    response:
      'LISUN products serve a wide range of industries worldwide:\n\n**LED & Lighting Manufacturers**\nComplete photometric, colorimetric, and electrical testing for R&D and QC.\n\n**Third-Party Testing Labs**\nUL, SGS, TUV, Intertek, and national metrology institutes trust LISUN instruments.\n\n**Research & Academia**\nCIE member — our instruments meet academic research standards globally.\n\n**Automotive Industry**\nEMC testing, headlamp photometry, interior lighting evaluation.\n\n**Home Appliance**\nSafety testing, energy efficiency testing.\n\n**Battery & Energy Storage**\nCell sorting, BMS validation, pack testing for EV and ESS applications.\n\n**Metrology Institutes**\nNIST, NIM, and national standards bodies rely on LISUN calibration-grade equipment.\n\nProducts exported to 150+ countries — quality recognized worldwide.\n\nWhich industry are you in? We can recommend the most suitable configuration.',
    priority: 12,
  },

  /* ── 18. Software & Data Export ── */
  {
    name: 'software_data',
    pattern: /(software|data|export|report|interface|API|USB|RS232|Ethernet|LAN|protocol|format|CSV|Excel|PDF|IES|LDT|Dialux|Relux)/i,
    response:
      'Every LISUN instrument includes professional analysis software:\n\n**Software Features:**\n• Real-time spectral scan & analysis\n• Calibration curve management\n• Kinetic measurement mode\n• Multi-wavelength analysis\n• Auto test report generation (customizable templates)\n• Data export: CSV, Excel, PDF\n\n**Communication Interfaces:**\n• USB (standard on all models)\n• Ethernet / LAN (remote control supported)\n• RS232 (selected models)\n\n**File Formats:**\n• Photometric data: IESNA (.ies), EULUMDAT (.ldt), CIE format\n• Compatible with: Dialux, Relux, AGI32\n• Spectral data: CSV, XML export\n\n**Remote Control:**\n• USB & Ethernet remote operation supported\n• Automation line integration ready\n• MES system connection available (custom project)\n\nSoftware updates are lifetime free.',
    priority: 13,
  },

  /* ── 19. Inquiry / Order Process ── */
  {
    name: 'how_to_order',
    pattern: /(how to order|how to buy|order process|place order|start|begin|first time|new customer|what should I do|next step)/i,
    response:
      'Getting started with LISUN is simple:\n\n**Step 1 — Inquiry**\nTell us what you need: product model, quantity, destination country.\n\n**Step 2 — Quotation**\nOur sales team prepares a detailed proposal within 24 hours.\n\n**Step 3 — Confirmation**\nReview specs, pricing, and terms. Sign the PI (Proforma Invoice).\n\n**Step 4 — Payment**\nTransfer deposit via T/T or pay via Alibaba Trade Assurance.\n\n**Step 5 — Production & QC**\nWe manufacture, test, and ship. Full CMS tracking available.\n\n**Step 6 — Delivery & Support**\nReceive equipment. Remote installation guidance + training included.\n\nReady to start? Just share:\n→ Product model(s) of interest\n→ Estimated quantity\n→ Your company name & country\n→ Your email address\n\nOur sales team will reach out within 24 hours!',
    priority: 14,
  },

  /* ── 20. Greeting ── */
  {
    name: 'greeting',
    pattern: /(hi|hello|hey|good morning|good afternoon|good evening|how are you|welcome)/i,
    response:
      'Hello! Welcome to LISUN Electronics (Shanghai) Co., Ltd.\n\nWe are a CIE member and ISO 9001 certified manufacturer of lighting & electrical test instruments, serving clients in 150+ countries since 2003.\n\nI can help you with:\n• Product catalog & technical specifications\n• Requesting a quotation\n• Standards & certification compliance\n• Delivery & shipping information\n• Scheduling a factory visit or demo\n• Customization & OEM inquiries\n\nWhat brings you to LISUN today?',
    priority: 99,
  },

  /* ── 21. Fallback ── */
  {
    name: 'fallback',
    pattern: /.*/,
    response:
      'Thank you for reaching out!\n\nTo better assist you, I would recommend speaking directly with our sales team.\n\n**Please provide the following for a prompt reply:**\n\n1. Your full name\n2. Company name\n3. Email address\n4. Product(s) of interest\n5. Target application / industry\n6. Country / region\n\n**Our sales team will contact you within 24 hours with:**\n→ Detailed product specifications\n→ Tailored quotation\n→ Lead time & shipping estimate\n→ After-sales service plan\n\nAlternatively, you can reach us directly:\n• Email: Sales@Lisungroup.com\n• Phone: +86(21) 5108-3341\n• WhatsApp: +86 138 1866 3384\n\nIs there anything else I can help with?',
    priority: 999,
  },
];

export function processMessage(input: string): {
  response: string;
  matchedPattern?: string;
  patternName?: string;
} {
  const trimmed = input.trim();
  if (!trimmed) {
    return { response: 'Please enter your question and I will be happy to assist you.' };
  }

  const sorted = [...qaPatterns].sort((a, b) => a.priority - b.priority);

  for (const qa of sorted) {
    const match = trimmed.match(qa.pattern);
    if (match) {
      const response =
        typeof qa.response === 'function' ? qa.response(match) : qa.response;
      return {
        response,
        matchedPattern: qa.pattern.toString(),
        patternName: qa.name,
      };
    }
  }

  return {
    response:
      'Sorry, I could not fully understand your question. Please try rephrasing it, or contact our sales team at Sales@Lisungroup.com for dedicated assistance.',
  };
}

export function generateId(): string {
  return Math.random().toString(36).substring(2, 11);
}
