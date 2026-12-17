<?php
// Synthetic routing probes, not customer conversations or quality scores.
// Exercise different phrasings, including a language switch.
return [
    'search_products' => [
        ['Which sphere fits a 60 cm lamp?', 'Test an outdoor streetlight', 'Compare LSG-1800A and LSG-6000', 'Which instrument measures colour?', 'Can you suggest a dust chamber?', 'Which models meet this specification?'],
        ['Which setup?', 'Does it fit?', 'Any alternatives?', 'Which one is cheaper?', 'What sizes are available?', 'Is there a smaller model?'],
        ['测光强用哪个型号？','能测这么大的样品吗？','有其他量程吗？','有什么配件？','哪台适合实验室？','两款设备差别在哪？'],
    ],
    'search_knowledge' => [
        ['Do you offer training?', 'Where is your office?', 'How can I arrange installation?', 'Do you offer calibration?', 'How long does delivery take?', 'Where can I see a demo?'],
        ['有现场培训吗？','可以远程吗？','怎么联系你们？','如何安排校准？','能发往国外吗？','如何预约演示？'],
    ],
    'conversation' => [
        ['Thanks, bye.', 'No further questions.', 'I prefer not to give you my number.', 'Hello!', '不用了，谢谢。', '再见。'],
    ],
    'get_download_links' => [
        ['Can you send the installer?', 'Where can I get the driver?', 'Download URL please', 'I lost the installation disc. Can I download it?', '给我软件下载地址', '驱动在哪下载？'],
        ['Just the download please.', 'I only need the installer.', 'Link again?', 'Where do I get the file?', '安装包发一下', '我想重新下载软件'],
    ],
    'search_manual' => [
        ['Screen stays black.', 'It freezes on startup.', 'The software will not open.', 'How do I export the report?', '连接失败怎么办？','仪器无法启动。'],
        ['Still the same error.', 'Now it says E4.', 'That did not help.', 'The display still flashes.', '还是无法连接。', '现在显示另一个错误。'],
        ['How do I reset the display?', 'Where is the export menu?', 'How do I install the driver?', 'Can I change the language?', '如何保存数据？','怎么查看报告？'],
    ],
    'warranty' => [
        ['Is it covered?', 'Warranty end date?', 'How much warranty remains?', 'When does coverage start?', '还在保修期吗？','保修到哪天？'],
    ],
    'request_support' => [
        ['Please have an engineer contact me.', 'Can a person take over?', 'I want a technician.', 'Connect me to service.', '请转人工。','请安排售后联系我。'],
    ],
    'clarify' => [
        ['Help.', 'Something is wrong.', 'It is strange.', 'I have a question.', '有个问题。','不太对。'],
        ['The thing.', 'Not sure.', 'A problem with it.', 'It behaves oddly.', '说不太清楚。','好像有点问题。'],
    ],
    'resolved' => [
        ['Fixed now, thanks.', 'It works!', 'Problem solved.', 'That was all.', '已经好了。','解决了，谢谢。'],
    ],
];
