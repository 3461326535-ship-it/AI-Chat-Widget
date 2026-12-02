// ===== FAB 图标颜色调试脚本 =====
// 在浏览器控制台中运行此脚本，或从 F12 Sources 面板加载
(function() {
  const fab = document.querySelector('.chat-fab');
  const fabIcon = document.querySelector('.fab-icon');

  if (!fabIcon) {
    console.log('❌ 未找到 .fab-icon 元素');
    return;
  }

  console.group('🔍 FAB 图标颜色调试');

  // 1. SVG 元素的计算样式
  const cs = getComputedStyle(fabIcon);
  console.log('📐 .fab-icon 计算样式:');
  console.log('  color:', cs.color);
  console.log('  fill:', cs.fill);
  console.log('  stroke:', cs.stroke);
  console.log('  opacity:', cs.opacity);

  // 2. SVG 内部 path/line 的计算样式
  const children = fabIcon.querySelectorAll('path, line, circle, rect');
  children.forEach((el, i) => {
    const pcs = getComputedStyle(el);
    console.log(`📐 内部元素 [${i}] (${el.tagName}) 计算样式:`);
    console.log('  fill:', pcs.fill);
    console.log('  stroke:', pcs.stroke);
    console.log('  color:', pcs.color);
  });

  // 3. 沿 DOM 树向上检查 color 的继承
  console.log('🌳 沿 DOM 树向上检查 color 属性:');
  let el = fabIcon;
  while (el) {
    const tag = el.tagName ? el.tagName.toLowerCase() : 'document';
    const cls = el.className && typeof el.className === 'string' ? '.' + el.className.split(' ').join('.') : '';
    const elcs = getComputedStyle(el);
    console.log(`  ${tag}${cls} → color: ${elcs.color}`);
    if (el === document.body || el === document.documentElement) break;
    el = el.parentElement;
  }

  // 4. 检查 chat-fab 按钮的计算样式
  if (fab) {
    const fabCs = getComputedStyle(fab);
    console.log('🎯 .chat-fab 计算样式:');
    console.log('  background:', fabCs.backgroundColor);
    console.log('  color:', fabCs.color);
  }

  // 5. 查找可能在覆盖的 CSS 规则
  console.log('🔎 查找覆盖 stroke/fill 的 CSS 规则...');
  const allSheets = Array.from(document.styleSheets);
  let foundRules = 0;
  allSheets.forEach(sheet => {
    try {
      const rules = Array.from(sheet.cssRules || []);
      rules.forEach(rule => {
        const ruleText = rule.cssText || '';
        if ((ruleText.includes('svg') || ruleText.includes('path') || ruleText.includes('stroke') || ruleText.includes('fill')) &&
            !ruleText.includes('lisun-chat') &&
            !ruleText.includes('fab-icon') &&
            (ruleText.includes('stroke:') || ruleText.includes('fill:'))) {
          try {
            if (rule.selectorText && fabIcon.matches(rule.selectorText)) {
              console.log(`  ⚠️ ${foundRules + 1}. 匹配 .fab-icon:`, rule.selectorText);
              console.log(`     规则: ${ruleText.substring(0, 250)}`);
              foundRules++;
            }
          } catch(e) {}
          try {
            const firstChild = fabIcon.children[0];
            if (rule.selectorText && firstChild && firstChild.matches(rule.selectorText)) {
              console.log(`  ⚠️ ${foundRules + 1}. 匹配内部 ${firstChild.tagName}:`, rule.selectorText);
              console.log(`     规则: ${ruleText.substring(0, 250)}`);
              foundRules++;
            }
          } catch(e) {}
        }
      });
    } catch(e) {}
  });
  if (foundRules === 0) {
    console.log('  ✅ 未发现外部 CSS 规则直接覆盖 SVG stroke/fill');
  }

  // 6. 检查内联样式
  if (fab) {
    console.log('🖊️ .chat-fab inline style:', fab.getAttribute('style') || '(无)');
  }
  console.log('🖊️ .fab-icon inline style:', fabIcon.getAttribute('style') || '(无)');

  // 7. 测试：强行设置 white
  console.log('🧪 测试：临时设置 stroke="white" (3秒后自动恢复)...');
  const origStroke = fabIcon.style.stroke;
  fabIcon.style.stroke = 'white';
  console.log('  设置后计算 stroke:', getComputedStyle(fabIcon).stroke);
  console.log('  👀 请观察图标是否变白 (变白=外部CSS覆盖, 不变=其他原因)');
  setTimeout(() => {
    fabIcon.style.stroke = origStroke;
    console.log('  ✅ 已恢复原始设置');
    console.groupEnd();
  }, 3000);

})();
