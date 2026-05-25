/**
 * @module MockInterceptor
 * @description Mock 数据拦截器。为探索、追问与收藏提供前端本地模拟能力。
 * @author Marx-Nexus Team
 * @version 1.1.0
 * @dependencies config.js, mock-data.js, client-identity.js
 *
 * @example
 * AppMockInterceptor.route('explore', '商品').then(function (data) {
 *     console.log(data.keyword);
 * });
 */
(function () {
    'use strict';

    /**
     * 根据请求类型路由到对应的 Mock 处理器。
     *
     * @param {string} requestType - 请求类型
     * @param {*} requestData - 请求数据
     * @returns {Promise<Object|string>} Mock 响应数据
     */
    function route(requestType, requestData) {
        var mockDelay = AppConfig.MOCK_DELAY_MS;

        return new Promise(function (resolve, reject) {
            setTimeout(function () {
                try {
                    var result = null;

                    switch (requestType) {
                        case 'explore':
                            result = handleExplore(requestData);
                            break;
                        case 'deepParse':
                            result = handleDeepParse(requestData);
                            break;
                        case 'favoritesList':
                            result = handleFavoritesList();
                            break;
                        case 'favoritesAdd':
                            result = handleFavoritesAdd(requestData);
                            break;
                        case 'favoritesRemove':
                            result = handleFavoritesRemove(requestData);
                            break;
                        case 'qna':
                            result = handleQNA(requestData);
                            break;
                        default:
                            reject(createError('UNKNOWN_REQUEST', '未知请求类型: ' + requestType));
                            return;
                    }

                    if (result === null) {
                        reject(createError('NOT_FOUND', '未找到对应 Mock 数据'));
                        return;
                    }

                    resolve(result);
                } catch (error) {
                    reject(createError('MOCK_ERROR', 'Mock 数据处理异常: ' + error.message));
                }
            }, mockDelay);
        });
    }

    /**
     * 处理概念探索请求。
     *
     * @param {string} conceptName - 概念名称
     * @returns {Object|null} 概念数据
     */
    function handleExplore(conceptName) {
        return AppMockData.getData(conceptName);
    }

    /**
     * 处理深度解析请求。
     *
     * @param {string} conceptName - 概念名称
     * @returns {string|null} 深度解析内容
     */
    function handleDeepParse(conceptName) {
        var conceptData = AppMockData.getData(conceptName);
        return conceptData ? conceptData.deep_explanation : null;
    }

    /**
     * 处理收藏列表读取请求。
     *
     * @returns {Object} { count, items[] }
     */
    function handleFavoritesList() {
        var favoriteItems = readFavoriteKeywords().map(function (keyword) {
            return buildFavoriteItem(keyword);
        }).filter(Boolean);

        return {
            count: favoriteItems.length,
            items: favoriteItems
        };
    }

    /**
     * 处理新增收藏请求。
     *
     * @param {Object} requestData - { keyword }
     * @returns {Object} { item, is_favorited }
     */
    function handleFavoritesAdd(requestData) {
        var keyword = requestData && requestData.keyword ? requestData.keyword : '';
        if (!AppMockData.getData(keyword)) {
            throw new Error('概念不存在，无法加入收藏');
        }

        var favoriteKeywords = readFavoriteKeywords();
        if (favoriteKeywords.indexOf(keyword) === -1) {
            favoriteKeywords.unshift(keyword);
            writeFavoriteKeywords(favoriteKeywords);
        }

        return {
            item: buildFavoriteItem(keyword),
            is_favorited: true
        };
    }

    /**
     * 处理取消收藏请求。
     *
     * @param {Object} requestData - { keyword }
     * @returns {Object} { keyword, removed, is_favorited }
     */
    function handleFavoritesRemove(requestData) {
        var keyword = requestData && requestData.keyword ? requestData.keyword : '';
        var favoriteKeywords = readFavoriteKeywords();
        var nextFavoriteKeywords = favoriteKeywords.filter(function (favoriteKeyword) {
            return favoriteKeyword !== keyword;
        });

        writeFavoriteKeywords(nextFavoriteKeywords);

        return {
            keyword: keyword,
            removed: nextFavoriteKeywords.length !== favoriteKeywords.length,
            is_favorited: false
        };
    }

    /**
     * 处理追问请求。
     *
     * @param {Object} requestData - 追问数据
     * @returns {string} Mock 回复
     */
    function handleQNA(requestData) {
        var conceptName = requestData.keyword || '';

        var mockResponses = {
            '商品': '接着刚才炸鸡店的例子，如果面包只是给自己吃，它只是产品；一旦拿去交换，它就成了商品。',
            '异化': '你创造的东西反过来支配你，这就是异化在现代生活中的直观表现。',
            '剩余价值': '剩余价值的关键，不在机器折旧，而在工人有一部分劳动时间没有得到报酬。',
            '绝对剩余价值': '让工人多干几个小时、工资却不同比例增加，这就是绝对剩余价值。',
            '相对剩余价值': '工作时长不变，但效率提升后必要劳动缩短，老板拿走的剩余部分就变多了。'
        };

        return mockResponses[conceptName] || ('关于“' + conceptName + '”，你可以继续沿当前分支深入，或切换到其他相关概念。');
    }

    /**
     * 读取当前匿名身份的收藏关键字列表。
     *
     * @returns {string[]} 收藏关键字数组
     */
    function readFavoriteKeywords() {
        if (!window.AppClientIdentity) {
            return [];
        }

        try {
            var storageKey = getFavoriteStorageKey();
            var rawValue = window.localStorage.getItem(storageKey);
            if (!rawValue) {
                return [];
            }

            var parsedValue = JSON.parse(rawValue);
            return Array.isArray(parsedValue) ? parsedValue : [];
        } catch (error) {
            return [];
        }
    }

    /**
     * 写入当前匿名身份的收藏关键字列表。
     *
     * @param {Array<string>} keywords - 收藏关键字数组
     */
    function writeFavoriteKeywords(keywords) {
        if (!window.AppClientIdentity) {
            return;
        }

        try {
            window.localStorage.setItem(getFavoriteStorageKey(), JSON.stringify(keywords));
        } catch (error) {
            console.warn('[MockInterceptor] 收藏 Mock 数据写入失败:', error.message);
        }
    }

    /**
     * 生成当前匿名身份对应的收藏存储键。
     *
     * @returns {string} localStorage 键名
     */
    function getFavoriteStorageKey() {
        return 'marx_nexus_favorites_' + AppClientIdentity.getClientId();
    }

    /**
     * 根据关键字构造收藏项视图数据。
     *
     * @param {string} keyword - 概念关键字
     * @returns {Object|null} 收藏项数据
     */
    function buildFavoriteItem(keyword) {
        var conceptData = AppMockData.getData(keyword);
        if (!conceptData) {
            return null;
        }

        return {
            keyword: conceptData.keyword,
            base_explanation: conceptData.base_explanation || '',
            created_at: 'Mock 收藏'
        };
    }

    /**
     * 创建标准错误对象。
     *
     * @param {string} code - 错误码
     * @param {string} message - 错误信息
     * @returns {Object} 错误对象
     */
    function createError(code, message) {
        return {
            status: 'error',
            code: code,
            message: message
        };
    }

    window.AppMockInterceptor = {
        route: route
    };

})();
