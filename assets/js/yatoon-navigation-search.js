/* Shared, deterministic matching for the topbar and tool directory. */
(function (root) {
    'use strict';
    var TRADITIONAL = '預約員優順時營業開關門顧訊備復還積禮儲價單項類錄匯遷設體驗證碼銷報統計數據圖顏體郵發廢換應該裡哪間訂級負載雙後臺歷連絡顯資產';
    var SIMPLIFIED  = '预约员优顺时营业开关门顾讯备复还积礼储价单项类录汇迁设体验证码销报统计数据图颜体邮发废换应该里哪间订级负载双后台历连络显资产';
    // Words people type around the thing they want ("how do I change the ...").
    var NOISE = /^(the|a|an|of|to|for|my|me|i|how|do|does|can|where|what|is|are|in|on|and|or|set|setup|change|edit|update|turn|enable|disable|show|hide|open|find|go|page|setting|settings|option|options|config|configure|configuration)$/;
    var NOISE_CJK = /(怎么样|怎么|如何|在哪里|在哪|哪里|设置|修改|更改|调整|开启|关闭|打开|显示|隐藏|我想|我要|想要|能不能|可以|功能|选项|页面|的|在|我|想|要|怎|吗|呢)/g;
    // Everyday words that mean the same thing as a label word.
    var SYNONYMS = {
        tip: ['tips', 'gratuity', '小费', '打赏'], tips: ['tip', 'gratuity', '小费'], gratuity: ['tip', 'tips', '小费'],
        price: ['pricing', 'cost', 'fee', 'rate', '价格', '价钱', '费用'], cost: ['price', 'fee', '价格', '费用'], fee: ['fees', 'charge', 'price', '费用'], charge: ['fee', 'fees'],
        hours: ['opening', 'schedule', 'open', 'closing', '营业时间', '开门'], schedule: ['hours', 'shift', 'calendar', '排班', '班次'], shift: ['schedule', '排班'],
        cancel: ['cancellation', 'cancelling', 'cancelled', '取消'], cancellation: ['cancel', '取消'], refund: ['refunds', 'return', '退款'],
        phone: ['mobile', 'cell', 'telephone', 'tel', 'number', '电话', '手机'], mobile: ['phone', 'cell', '手机'], text: ['sms', 'texting', 'message', '短信'], sms: ['text', 'texting', '短信'], whatsapp: ['wa', 'text'],
        email: ['e-mail', 'mail', 'emails', '邮件', '邮箱'], mail: ['email', '邮件'],
        logo: ['brand', 'branding', 'image', 'picture', 'icon', '标志', '徽标', '商标'], brand: ['branding', 'logo', 'identity', '品牌'], color: ['colour', 'colors', 'palette', 'theme', '颜色', '配色'], colour: ['color', 'colors', '颜色'], theme: ['skin', 'style', 'look', 'appearance', '主题', '外观'], font: ['typography', 'typeface', 'text', '字体'],
        login: ['sign in', 'signin', 'log in', 'account', 'password', '登录'], signin: ['login', 'sign in', 'account', '登录'], password: ['pin', 'login', '密码'], pin: ['passcode', 'password', 'code', '密码', '口令'],
        staff: ['employee', 'employees', 'team', 'technician', 'tech', 'stylist', 'worker', '员工', '技师'], employee: ['staff', 'team', '员工'], technician: ['staff', 'tech', '技师'], worker: ['staff', 'employee'],
        customer: ['client', 'clients', 'guest', 'customers', '顾客', '客户'], client: ['customer', 'customers', '客户'], guest: ['customer', 'client', 'walk-in'],
        service: ['services', 'treatment', 'menu', 'item', '服务', '项目'], addon: ['add-on', 'extra', 'option', '加项'], 'add-on': ['addon', 'extra', 'option'],
        deposit: ['prepay', 'prepayment', 'down payment', 'advance', '定金', '押金', '订金'], prepay: ['deposit', 'prepayment', '预付'], payment: ['payments', 'pay', 'checkout', 'card', '支付', '付款'], pay: ['payment', 'payments', 'checkout', '支付'],
        reminder: ['reminders', 'notify', 'notification', 'alert', '提醒'], notification: ['notifications', 'notify', 'reminder', 'alert', 'email', '通知'], notify: ['notification', 'alert', 'reminder', '通知'],
        holiday: ['closed', 'vacation', 'day off', 'closure', '假日', '节假日'], vacation: ['holiday', 'closed', 'day off', '休假'], closed: ['holiday', 'closure', 'vacation', '休息'],
        waitlist: ['wait list', 'queue', 'waiting', '候补', '排队'], queue: ['waitlist', 'walk-in', 'turn', 'line', '排队'], 'walk-in': ['walkin', 'walk in', 'queue', 'turn', '顾客'], turn: ['rotation', 'queue', 'next', '轮牌'],
        backup: ['export', 'restore', 'download', 'archive', '备份'], export: ['download', 'backup', 'csv', '导出'], import: ['upload', 'migrate', 'csv', '导入'],
        coupon: ['discount', 'promo', 'code', 'voucher', '优惠券', '折扣'], discount: ['coupon', 'promo', 'sale', '折扣'], promo: ['coupon', 'discount', '促销'],
        review: ['reviews', 'rating', 'feedback', 'google', '评价', '评论'], rating: ['review', 'stars', 'star', '评分'],
        point: ['points', 'loyalty', 'rewards', '积分'], points: ['loyalty', 'rewards', '积分'], loyalty: ['points', 'rewards', '积分'],
        commission: ['payroll', 'wage', 'wages', 'pay', 'earnings', '提成', '佣金'], payroll: ['commission', 'wages', '工资'], earnings: ['commission', 'income', 'tips', '收入'],
        tax: ['taxes', 'vat', 'sales tax', '税', '税率'], invoice: ['receipt', 'bill', '发票', '收据'], receipt: ['invoice', '收据'],
        language: ['languages', 'translation', 'locale', 'lang', '语言'], translate: ['language', '翻译'], timezone: ['time zone', 'tz', 'clock', '时区'], currency: ['money', 'dollar', '币种', '货币'],
        google: ['gcal', 'calendar', '谷歌'], calendar: ['gcal', 'outlook', 'ical', 'google', '日历'], outlook: ['microsoft', 'calendar', '微软'],
        ai: ['assistant', 'chatbot', 'gpt', 'claude', '智能'], chatbot: ['ai', 'assistant', 'chat'], app: ['portal', 'pwa', 'install', 'staff app', '员工应用'], portal: ['app', 'account', 'my appointments', '客户门户'],
        face: ['passkey', 'touch id', 'biometric'], passkey: ['face id', 'touch id', 'biometric', 'fingerprint'],
        short: ['shortcode', 'embed'], shortcode: ['embed', 'page', 'link', '短代码'], embed: ['shortcode', 'iframe', 'widget', '嵌入'], link: ['url', 'shortcode', 'embed', '链接'],
        iphone: ['staff app', 'install', 'pwa', 'home screen', 'push', 'ios'], ios: ['iphone', 'staff app', 'install', 'pwa'], android: ['staff app', 'install', 'pwa'], install: ['pwa', 'home screen', 'staff app', 'app'], pwa: ['install', 'home screen', 'staff app'],
        switcher: ['switch', 'selector', 'select', 'toggle', 'dropdown'], selector: ['switcher', 'switch', 'dropdown'], icon: ['图标', 'button', 'avatar'], header: ['top bar', 'topbar', 'banner', '顶部栏', '页头'], banner: ['header', 'top bar'],
        photo: ['image', 'picture', 'gallery', '照片', '图片'], gallery: ['photos', 'images', 'catalog', '图库'], image: ['photo', 'picture', 'logo', '图片']
    };
    var REVERSE = {};
    Object.keys(SYNONYMS).forEach(function (key) {
        SYNONYMS[key].forEach(function (word) { (REVERSE[word] = REVERSE[word] || []).push(key); });
    });
    function normalize(value) {
        var text = String(value || '');
        if (text.normalize) text = text.normalize('NFKC');
        text = text.replace(/[㐀-鿿]/g, function (character) {
            var index = TRADITIONAL.indexOf(character);
            return index < 0 ? character : SIMPLIFIED[index];
        });
        return text.toLocaleLowerCase().replace(/[\s\-–—_&/›>，。！？、：；:;,.!?()'"“”‘’·]+/g, ' ').trim();
    }
    var CJK = /[㐀-鿿]/;
    function stem(token) {
        if (token.length > 5 && /ies$/.test(token)) return token.slice(0, -3) + 'y';
        if (token.length > 5 && /(ing|ers)$/.test(token)) return token.slice(0, -3);
        if (token.length > 4 && /(es|ed|er)$/.test(token)) return token.slice(0, -2);
        if (token.length > 3 && /s$/.test(token)) return token.slice(0, -1);
        return token;
    }
    function editOne(a, b) {
        if (a === b) return true;
        var la = a.length, lb = b.length;
        if (Math.abs(la - lb) > 1) return false;
        var i = 0, j = 0, edits = 0;
        while (i < la && j < lb) {
            if (a[i] === b[j]) { i++; j++; continue; }
            if (++edits > 1) return false;
            if (la > lb) i++; else if (lb > la) j++; else { i++; j++; }
        }
        return edits + (la - i) + (lb - j) <= 1;
    }
    function tokenize(query) {
        var q = normalize(query);
        if (!q) return [];
        q = q.replace(NOISE_CJK, function (m, _x, offset, whole) { return whole.length > m.length ? ' ' : m; });
        var tokens = q.split(/\s+/).filter(Boolean);
        var kept = tokens.filter(function (t) { return !NOISE.test(t); });
        return kept.length ? kept : tokens;
    }
    // A token is found when the word, its singular, a synonym, or (for CJK) most of its two-character pairs appear.
    // Returns 0 = exact substring, 1 = stem/synonym, 2 = typo/partial CJK, -1 = not found.
    function tokenLevel(token, haystack, words) {
        if (haystack.indexOf(token) !== -1) return 0;
        var base = stem(token);
        if (base !== token && base.length > 2 && haystack.indexOf(base) !== -1) return 1;
        var syn = (SYNONYMS[token] || []).concat(SYNONYMS[base] || [], REVERSE[token] || [], REVERSE[base] || []);
        for (var i = 0; i < syn.length; i++) { if (haystack.indexOf(normalize(syn[i])) !== -1) return 1; }
        if (CJK.test(token) && token.length >= 3) {
            // Chinese has no spaces: count how much of the phrase is covered by two-character words that are present.
            var covered = [], c;
            for (c = 0; c < token.length; c++) covered.push(false);
            for (var k = 0; k < token.length - 1; k++) {
                if (haystack.indexOf(token.substr(k, 2)) !== -1) { covered[k] = true; covered[k + 1] = true; }
            }
            var chars = 0;
            for (c = 0; c < covered.length; c++) { if (covered[c]) chars++; }
            if (chars / token.length >= 0.5) return 2;
        } else if (token.length >= 5) {
            for (var w = 0; w < words.length; w++) { if (editOne(token, words[w])) return 2; }
        }
        return -1;
    }
    function score(item, query) {
        var full = normalize(query);
        if (!full) return 0;
        var label = normalize(item.label), keywords = normalize(item.keywords), path = normalize(item.path);
        var haystack = label + ' ' + keywords + ' ' + path;
        var words = haystack.split(' ');
        var tokens = tokenize(query);
        var worst = 0;
        for (var i = 0; i < tokens.length; i++) {
            var level = tokenLevel(tokens[i], haystack, words);
            if (level < 0) return Infinity;
            if (level > worst) worst = level;
        }
        if (label === full) return 0;
        if (label.indexOf(full) === 0) return 1;
        if (label.indexOf(full) !== -1) return 2;
        if ((' ' + keywords + ' ').indexOf(' ' + full + ' ') !== -1) return 3;
        if (keywords.indexOf(full) !== -1) return 4;
        var labelWords = label.split(' ');
        var inLabel = tokens.every(function (t) { return tokenLevel(t, label, labelWords) >= 0 && tokenLevel(t, label, labelWords) < 2; });
        if (!worst) {
            // Every word is literally present; prefer hits in the title over hits only in keywords.
            return inLabel ? 4.5 : 5;
        }
        return (inLabel ? 4.8 : 5) + worst;
    }
    // When nothing matches every word, still offer pages that match most of them.
    function partial(items, query) {
        var tokens = tokenize(query);
        if (tokens.length < 2) return [];
        var need = Math.max(1, Math.ceil(tokens.length / 2));
        return items.map(function (item, position) {
            var haystack = normalize(item.label) + ' ' + normalize(item.keywords) + ' ' + normalize(item.path), words = haystack.split(' '), hits = 0;
            tokens.forEach(function (t) { if (tokenLevel(t, haystack, words) >= 0) hits++; });
            return { item: item, position: position, hits: hits };
        }).filter(function (row) { return row.hits >= need; })
            .sort(function (a, b) { return b.hits - a.hits || a.position - b.position; })
            .map(function (row) { return row.item; });
    }
    function find(items, query) {
        var strict = items.map(function (item, position) { return { item: item, position: position, score: score(item, query) }; })
            .filter(function (row) { return Number.isFinite(row.score); })
            .sort(function (a, b) {
                // Same relevance: whole pages before single settings, then the shorter (more specific) title.
                return a.score - b.score || (a.item.setting ? 1 : 0) - (b.item.setting ? 1 : 0) || String(a.item.label).length - String(b.item.label).length || a.position - b.position;
            })
            .map(function (row) { return row.item; });
        return strict.length ? strict : partial(items, query);
    }
    root.YatoonNavigationSearch = { normalize: normalize, score: score, find: find, tokenize: tokenize };
})(typeof window === 'undefined' ? globalThis : window);
