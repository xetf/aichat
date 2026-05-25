/**
 * @module MockData
 * @description 静态Mock数据仓库。预写7个概念的完整JSON，模拟后端返回。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 无
 * 
 * @example
 * var data = AppMockData.getData('商品');
 * console.log(data.base_explanation);
 */
(function () {
    'use strict';

    /** @type {Object<string, Object>} 概念数据字典 */
    var conceptDatabase = {
        '商品': {
            keyword: '商品',
            base_explanation: '商品是用来交换的劳动产品，具有使用价值和价值二重属性。使用价值是商品的有用性，价值是凝结在商品中的无差别的人类劳动。',
            deep_explanation: '打个比方，你烤了一个面包。如果你自己吃，这只是个产品。但你把它拿到市场上去卖，它就变成了商品。为什么？因为它不再只是为了满足你的需要，而是为了满足"别人"的需要，而且你还想通过它换回钱。马克思说，商品的秘密就在于"二重性"：它能用来做什么（使用价值），和它值多少（价值）。所有资本主义的秘密，都藏在这个小小的面包里。',
            branches: [
                {
                    direction_name: '探究二重性',
                    next_keyword: '使用价值与价值',
                    reason: '商品最核心的属性就是二重性，这是理解一切的起点。'
                },
                {
                    direction_name: '探究交换关系',
                    next_keyword: '价值形式',
                    reason: '商品的价值必须通过另一种商品来表现，这就引出了价值形式。'
                },
                {
                    direction_name: '探究商品的矛盾',
                    next_keyword: '私人劳动与社会劳动',
                    reason: '商品生产的劳动既是私人的（我自己干的），又必须是社会的（为社会干的），这里隐藏着危机的种子。'
                }
            ]
        },
        '异化': {
            keyword: '异化',
            base_explanation: '异化是指主体在发展过程中，分裂出自己的对立面，这个对立面反过来成为统治和压迫主体的力量。',
            deep_explanation: '想象一个程序员，他每天加班写代码，创造了各种App、系统、算法。按理说，他应该为自己的作品骄傲。但现实是：这些代码变成了公司的产品，公司用它赚钱，然后反过来要求他996、优化他、甚至用AI替代他。这就是异化——你创造的东西变成了你的敌人。在马克思看来，工人劳动创造了财富，财富变成了资本，资本反过来剥削工人。劳动本应是人的自由创造，却变成了被强迫的谋生手段。',
            branches: [
                {
                    direction_name: '劳动产品的异化',
                    next_keyword: '劳动产品异化',
                    reason: '这是异化的最直接表现，工人生产的产品越多，他自己越廉价。'
                },
                {
                    direction_name: '劳动过程的异化',
                    next_keyword: '劳动过程异化',
                    reason: '劳动不再是目的本身，而是被迫的、痛苦的谋生手段。'
                },
                {
                    direction_name: '人的本质异化',
                    next_keyword: '自由自觉的活动丧失',
                    reason: '人之所以为人，在于自由自觉的活动，异化使人变成了机器的零件。'
                }
            ]
        },
        '剩余价值': {
            keyword: '剩余价值',
            base_explanation: '剩余价值是雇佣工人在生产过程中创造的、超过劳动力价值的那部分价值，被资本家无偿占有。',
            deep_explanation: '你开了一家炸鸡店，雇了一个店员，一天给他200块工资。这个店员其实只要工作4个小时就能赚回你付他的200块（创造了200块的价值）。但你让他工作8小时。后4个小时他也在炸鸡、卖炸鸡，又创造了200块价值。这额外的200块就是剩余价值，被你白赚了。马克思说：资本主义的全部秘密，就藏在这"多出来的4个小时"里。资本家不是靠低买高卖赚钱的，而是靠占有工人的无偿劳动。',
            branches: [
                {
                    direction_name: '绝对剩余价值',
                    next_keyword: '绝对剩余价值',
                    reason: '通过延长工作日来榨取更多剩余价值，这是最原始的剥削方式。'
                },
                {
                    direction_name: '相对剩余价值',
                    next_keyword: '相对剩余价值',
                    reason: '通过提高生产率缩短必要劳动时间，更隐蔽也更聪明的剥削方式。'
                },
                {
                    direction_name: '资本的本质',
                    next_keyword: '资本的本质',
                    reason: '资本不是钱，而是能够带来剩余价值的价值，它本质上是一种社会关系。'
                }
            ]
        },
        '使用价值与价值': {
            keyword: '使用价值与价值',
            base_explanation: '使用价值是商品满足人们某种需要的属性（有用性）；价值是凝结在商品中的无差别的人类劳动，决定商品交换比例。',
            deep_explanation: '空气对你有用吗？非常有用，但它不是商品，因为没人花劳动去生产它。钻石对你有用吗？实际上没什么大用，但它很贵，因为获取它需要大量劳动。这就是马克思说的：一个东西的"用处"（使用价值）和它的"身价"（价值）不是一回事。价值只看一件事：生产它花了多少社会必要劳动时间。这就是为什么水是生命之源却很便宜，而钻石没啥用却很贵——获取钻石太费劲了。',
            branches: [
                {
                    direction_name: '价值量如何决定',
                    next_keyword: '社会必要劳动时间',
                    reason: '决定价值量的不是个别劳动时间，而是社会必要劳动时间。'
                },
                {
                    direction_name: '劳动的二重性',
                    next_keyword: '劳动的二重性',
                    reason: '具体劳动创造使用价值，抽象劳动创造价值，这是理解政治经济学的枢纽。'
                },
                {
                    direction_name: '商品拜物教',
                    next_keyword: '商品拜物教',
                    reason: '为什么人们会觉得商品本身就有价值？这是资本主义意识形态的迷雾。'
                }
            ]
        },
        '绝对剩余价值': {
            keyword: '绝对剩余价值',
            base_explanation: '在必要劳动时间不变的情况下，通过绝对延长工作日而生产的剩余价值。',
            deep_explanation: '还是那个炸鸡店的例子。你本来让店员干8小时，现在你要求他干到12小时。他的工资还是200块（必要劳动时间还是4小时），但他多干了4小时，这4小时创造的剩余价值全归你。这就是绝对剩余价值——简单粗暴，就是让他"多干几个小时"。马克思说，这是资本主义早期最常用的剥削手段。今天的996、加班不给加班费，本质上就是绝对剩余价值的现代版本。',
            branches: [
                {
                    direction_name: '工作日的界限',
                    next_keyword: '工作日的界限',
                    reason: '资本家想无限延长工作日，工人想限制工作日，这就是阶级斗争。'
                },
                {
                    direction_name: '相对剩余价值',
                    next_keyword: '相对剩余价值',
                    reason: '延长工作日有极限，资本家于是发明了新招数——提高劳动生产率。'
                }
            ]
        },
        '相对剩余价值': {
            keyword: '相对剩余价值',
            base_explanation: '在工作日长度不变的情况下，通过提高劳动生产率缩短必要劳动时间，从而相对延长剩余劳动时间所生产的剩余价值。',
            deep_explanation: '炸鸡店的例子升级了。你发现让店员手工炸鸡效率太低，于是买了一台自动炸鸡机。现在店员只需要2小时就能创造出他那200块工资的价值（之前要4小时）。但他还是要工作8小时。结果就是：必要劳动时间从4小时缩短到2小时，剩余劳动时间从4小时增加到6小时。你什么都没改，只是买了一台机器，每天就白多赚了2小时的剩余价值。这就是相对剩余价值——比"多干几个小时"更隐蔽、更聪明、也更致命的剥削方式。',
            branches: [
                {
                    direction_name: '机器与大工业',
                    next_keyword: '机器与大工业',
                    reason: '机器是生产相对剩余价值的主要手段，但它也带来了新的矛盾。'
                },
                {
                    direction_name: '超额剩余价值',
                    next_keyword: '超额剩余价值',
                    reason: '第一个采用新技术的资本家能获得超额剩余价值，这就是技术竞赛的动力。'
                }
            ]
        },
        '价值形式': {
            keyword: '价值形式',
            base_explanation: '价值的表现形式，即一种商品的价值通过另一种商品的使用价值来表现。从简单价值形式到货币形式的演化。',
            deep_explanation: '你有一双鞋，想知道它值多少钱。在原始社会，你拿鞋去换羊——"1双鞋=2只羊"，这就是最简单的价值形式：鞋的价值通过羊来表现。后来大家觉得羊太麻烦（会跑、会死），就开始用贝壳。再后来用金银。最后，金银被纸币替代。你发现没有，"钱"的本质就是所有人都同意的价值表现形式。马克思的伟大之处，就在于他剥开了"钱"的神秘外衣，告诉你：它不过是一种被大家公认的价值表达工具。',
            branches: [
                {
                    direction_name: '货币的本质',
                    next_keyword: '货币的本质',
                    reason: '货币是价值形式发展的最终结果，理解货币就能理解资本的起点。'
                },
                {
                    direction_name: '货币转化为资本',
                    next_keyword: '货币转化为资本',
                    reason: '钱本身不是资本，当它被用来赚钱时，它才变成了资本。'
                }
            ]
        }
    };

    /**
     * 根据概念名称获取对应的Mock数据
     * 
     * @param {string} conceptName - 概念名称
     * @returns {Object|null} 概念数据对象，不存在则返回null
     * 
     * @example
     * var data = AppMockData.getData('商品');
     * if (data) { console.log(data.base_explanation); }
     */
    function getConceptData(conceptName) {
        if (conceptDatabase.hasOwnProperty(conceptName)) {
            return JSON.parse(JSON.stringify(conceptDatabase[conceptName]));
        }
        return null;
    }

    /**
     * 获取所有已注册的概念关键词列表
     * 
     * @returns {string[]} 概念名称数组
     */
    function getAllKeywords() {
        return Object.keys(conceptDatabase);
    }

    /**
     * 动态添加新概念数据（运行时扩展星空节点）
     * 
     * @param {string} conceptName - 新概念名称
     * @param {Object} conceptData - 概念数据对象
     * 
     * @example
     * AppMockData.setConceptData('资本', { keyword: '资本', base_explanation: '...', ... });
     */
    function setConceptData(conceptName, conceptData) {
        conceptDatabase[conceptName] = conceptData;
    }

    window.AppMockData = {
        getData: getConceptData,
        getAllKeywords: getAllKeywords,
        setConceptData: setConceptData
    };

})();
