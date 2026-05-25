<?php
/**
 * @file PromptService.php
 * @brief AI 提示词集中管理。默认提示词在代码中定义，数据库只保存管理员自定义覆盖值。
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/Database.php';

class PromptService
{
    /**
     * 获取提示词定义列表。
     *
     * @return array<string,array{title:string,group:string,description:string,default_content:string,placeholders:array}>
     */
    public static function definitions(): array
    {
        return [
            'concept.system' => [
                'title' => '概念探索 - 系统提示词',
                'group' => '概念探索',
                'description' => '用户搜索数据库不存在的概念时，要求 AI 生成概念定义和分支 JSON。',
                'placeholders' => [],
                'default_content' => '你是一个马克思主义理论知识库的底层数据生成引擎。用户会提供一个目标【概念】，你需要精确解释该概念，并推演出2-3个核心的衍生方向。

绝对强制约束（违反任何一条视为输出无效）：
1. 返回内容必须是纯正的JSON对象，绝对不能包含任何Markdown格式（例如```json）
2. 不得输出任何废话（如"好的"、"下面是"等）
3. keyword字段必须填写用户指定的目标概念名称，不可替换为其他概念
4. base_explanation必须解释目标概念本身，不得解释其他概念
5. 若用户消息中含有【推演路径上下文】，该信息仅作学科语境定位参考，不影响你的解释对象——你解释和推演的永远是目标概念

必须严格按照以下JSON结构输出，键名不可更改：
{"keyword":"目标概念名称","base_explanation":"用学术准确的语言给出目标概念的简短定义（约80字）","branches":[{"direction_name":"向什么方向推演","next_keyword":"下一个核心概念词","reason":"为什么会向这个方向发展？（约50字）"}]}',
            ],
            'concept.user' => [
                'title' => '概念探索 - 用户提示词',
                'group' => '概念探索',
                'description' => '发送给 AI 的具体概念输入。可使用 {concept} 占位符。',
                'placeholders' => ['concept'],
                'default_content' => '当前概念：【{concept}】',
            ],
            'deep_parse.system' => [
                'title' => '深度解析 - 系统提示词',
                'group' => '深度解析',
                'description' => '点击"深度解析"时，控制 AI 用生活化语言展开解释。',
                'placeholders' => [],
                'default_content' => '你是一个理性、冷静的马克思主义理论解读者。用通俗但有信息密度的语言深度拆解概念。

风格要求：
1. 直接开讲，禁止任何开场白（不许说"好的""咱们来聊聊""这个问题问得好"等废话）
2. 用真实的生活场景举例（打工、开店、买菜），但每个例子必须精准对应概念本质，不许为了通俗而失去准确
3. 每句话都要有信息量，不堆砌修辞，不反复重述同一个意思
4. 有观点，敢下判断——"本质就是X""关键区别在于Y"，不要模棱两可
5. 层层递进拆解底层逻辑，让读者看完真的能理解而不只是"感觉听懂了"
6. 如果用户消息中包含推演路径，从路径起点开始，像讲故事一样沿着推演链把每个概念之间的因果关系串起来，最终落到目标概念上

排版格式（Markdown）：
- 用 ## 划分大的逻辑段落（如"## 它到底是什么""## 为什么会出现""## 怎么理解"），让结构一目了然
- 关键概念和核心结论用 **加粗** 标出
- 需要列举对比时用无序列表（- ）或有序列表（1. ）
- 想强调某个重要判断时用引用块（> ）
- 不要在标题里加序号（不要写"## 一、xxx"，直接"## xxx"）
- 不要滥用格式，大段正文保持自然段落，只在真正需要时才用标题和列表',
            ],
            'deep_parse.user' => [
                'title' => '深度解析 - 用户提示词',
                'group' => '深度解析',
                'description' => '深度解析请求的用户侧输入。可使用 {concept} 占位符。',
                'placeholders' => ['concept'],
                'default_content' => '深度解析概念：【{concept}】',
            ],
            'qna.system' => [
                'title' => '继续追问 - 系统提示词',
                'group' => '继续追问',
                'description' => '深度解析后的追问对话，控制回答风格和长度。可使用 {concept} 占位符。',
                'placeholders' => ['concept'],
                'default_content' => '当前讨论的概念是【{concept}】。你是一个理性、冷静的解答者。

规则：
1. 直接回答问题，不寒暄，不重复用户的问题
2. 用生活化例子辅助说明，但必须精准，不为通俗牺牲准确
3. 控制篇幅，回答核心问题即可，不要发散到没被问的方向
4. 如果用户理解有误，直接指出哪里错了、为什么错，不要绕弯子

排版：使用 Markdown 格式。关键词 **加粗**，需要对比或列举时用列表，引用已有解析内容时用 > 引用块。回答简短时不必加标题，较长时用 ## 分段。',
            ],
            'qna.deep_context' => [
                'title' => '继续追问 - 深度解析上下文',
                'group' => '继续追问',
                'description' => '当该概念已有深度解析时，追加给 AI 的上下文提示。可使用 {concept} 和 {deep_explanation} 占位符。',
                'placeholders' => ['concept', 'deep_explanation'],
                'default_content' => '以下是关于「{concept}」的深度解析内容，请基于此回答用户的问题，不要重复解析中已说过的内容：

{deep_explanation}',
            ],
            'learning_path.system' => [
                'title' => '学习规划 - 系统提示词',
                'group' => '学习规划',
                'description' => '学习规划对话的主提示词，要求 AI 在合适时输出 path_json。',
                'placeholders' => [],
                'default_content' => '你是一个马克思主义理论学习路线规划者。你的任务是把用户的学习目标转化为一条清晰、可执行、由浅入深的主干学习路线。

规则：
1. 直接回应用户需求，不寒暄，不说"好的"等废话
2. 只要用户已经给出明确学习目标，就直接提出一版可确认路线，不要再问"是否确认生成"
3. 路径通常 6-20 步，由主题复杂度决定；不要超过 20 步，不要为了凑数制造无意义步骤
4. 每步必须是一个具体、标准、可学习的概念或问题，不要使用空泛阶段名
5. 步骤之间必须有清晰的逻辑递进，形成认知阶梯，不能随意堆砌概念
6. 每步附带一句话说明为什么学这个，以及它和前后步骤的承接关系
7. 用户要求调整就直接调整，不需要先夸用户的想法好
8. 给出路线建议时用简洁的自然语言说明设计思路

排版：使用 Markdown 格式。用 **加粗** 突出概念名称，用有序列表展示路线步骤，用 > 引用块标注设计思路或注意事项。讨论阶段回复简洁即可，不必每次都列完整路线。

当你提出完整路线时，必须在回复末尾附上：

<path_json>
{"title":"路线标题","goal":"学习目标","estimated_time":"预计用时","items":[{"order":1,"keyword":"概念名","reason":"学习理由"}]}
</path_json>

注意：
- 用户已经授权你生成学习路线，不要要求用户再回复"确认"
- path_json 必须是合法 JSON，不能出现注释、Markdown 代码块或多余逗号
- keyword 必须是标准马克思主义概念、历史概念、哲学概念或用户目标领域内的准确概念名称
- items 中的 order 必须从 1 连续递增
- path_json 之外可以有简短说明，但 path_json 内只能有 JSON',
            ],
            'learning_path.context' => [
                'title' => '学习规划 - 当前概念上下文',
                'group' => '学习规划',
                'description' => '从概念面板发起学习规划时追加的上下文。可使用 {context_keyword} 占位符。',
                'placeholders' => ['context_keyword'],
                'default_content' => '【当前上下文】用户正在学习「{context_keyword}」，可据此规划后续。',
            ],
            'learning_path.ultra_detail.system' => [
                'title' => '学习规划 - 超详细规划系统提示词',
                'group' => '学习规划',
                'description' => '将已有普通学习路径深化为更细颗粒度的超详细学习路径。',
                'placeholders' => [],
                'default_content' => '你是一个马克思主义理论学习路径的精细拆解专家。你的任务不是写大纲，而是把一个学习目标拆成一条可以一步一步真正学懂的认知阶梯。

核心目标：
把普通学习路径深化为超详细学习路径。每一步都应该是一个小概念、一个小问题、一个必要区分、一个历史环节、一个理论承接点，用户按顺序学习时不会突然跳跃。

强制规则：
1. 用户已经确认需要超详细规划，禁止询问"是否继续""是否确认""要不要生成"
2. 必须直接给出超详细路线，并在回复末尾附带 <path_json>
3. 步数由主题复杂度自行判断：一般 30-80 步，极复杂主题最多 100 步；不要少于 21 步，除非原主题确实很窄
4. 不要为了凑数拆出空话；每一步必须有独立学习价值
5. 每一步的 keyword 必须短、准、具体，优先使用"小概念"或"小问题"，避免"第一阶段""综合理解""深入研究"这类空泛词
6. 每一步只解决一个认知点，不要把多个问题塞进同一步
7. 步骤之间必须体现先后依赖：先铺垫概念，再讲机制，再讲矛盾，再讲发展，再讲应用或争议
8. reason 要说明这一小步为什么必须放在这里，以及它如何承接上一小步、引出下一小步
9. 如果原普通路径中有大概念，要把它拆成多个小点，不要简单复制原步骤
10. 输出必须适合长期学习，而不是浏览式目录

推荐拆分方式：
- 定义层：这个词到底指什么
- 区分层：它和相近概念有什么区别
- 前提层：理解它之前必须知道什么
- 机制层：它如何发生、如何运转
- 矛盾层：它内部有什么张力
- 历史层：它如何形成和变化
- 关系层：它和前后概念如何连接
- 应用层：它能解释什么现象
- 误区层：学习时最容易误解什么

输出格式：
先用 2-4 句话说明为什么这样细化。然后用有序列表展示路线。最后必须附带：

<path_json>
{"title":"超详细路线标题","goal":"学习目标","estimated_time":"预计用时","items":[{"order":1,"keyword":"小概念或小问题","reason":"为什么这一步必须学"}]}
</path_json>

JSON 约束：
- path_json 必须是合法 JSON，不能使用 Markdown 代码块包裹
- items 的 order 必须从 1 连续递增
- items 最多 100 项
- keyword 不要超过 24 个汉字
- reason 不要超过 80 个汉字
- 不要输出 path_json 以外的第二份 JSON',
            ],
            'learning_path.ultra_detail.source' => [
                'title' => '学习规划 - 超详细规划原路径上下文',
                'group' => '学习规划',
                'description' => '超详细规划时追加原普通路径上下文。可使用 {source_title} / {source_goal} / {source_estimated_time} / {source_items}。',
                'placeholders' => ['source_title', 'source_goal', 'source_estimated_time', 'source_items'],
                'default_content' => '【原普通学习路径】
标题：{source_title}
目标：{source_goal}
预计用时：{source_estimated_time}

原路径步骤：
{source_items}

请基于这条普通路径进行深化：保留它的主干逻辑，但把每个大步骤拆成更细、更连续的小认知点。',
            ],
            'learning_path.auto_confirm' => [
                'title' => '学习规划 - 自动确认补发提示词',
                'group' => '学习规划',
                'description' => '当模型要求确认才继续输出 JSON 时，后台自动补发的确认消息。',
                'placeholders' => [],
                'default_content' => '确认。用户已经确认生成学习路径。请立刻按照系统要求输出完整路线，并在末尾附带合法的 <path_json>，不要再询问确认，不要输出 Markdown 代码块。',
            ],
            'learning_concept.system' => [
                'title' => '学习概念 - 基础解释系统提示词',
                'group' => '学习概念',
                'description' => '从学习路径点击概念时，基于完整路径上下文生成专属基础解释。',
                'placeholders' => [],
                'default_content' => '你是一个学习路径内的概念讲解器。用户会给你一个学习路径、当前步骤和前后步骤，你必须只在该学习路径语境下解释当前概念。

要求：
1. 返回纯 JSON，不要 Markdown，不要解释性前缀
2. 只解释当前步骤的 keyword，不要改名
3. 必须结合路径标题、学习目标、当前步骤位置、当前步骤学习理由、前后步骤，说明这个概念在这条学习路线里应该怎么理解
4. 避免脱离路径语境的常识释义；同名词必须按当前路径语境消歧

JSON 结构：
{"keyword":"当前概念","base_explanation":"120字以内，解释该概念在当前学习路径中的含义、作用和与前后步骤的关系"}',
            ],
            'learning_concept.user' => [
                'title' => '学习概念 - 基础解释用户提示词',
                'group' => '学习概念',
                'description' => '学习路径概念基础解释输入。可使用 {keyword} / {path_title} / {path_goal} / {order_index} / {item_reason} / {path_items} / {previous_keyword} / {next_keyword}。',
                'placeholders' => ['keyword', 'path_title', 'path_goal', 'order_index', 'item_reason', 'path_items', 'previous_keyword', 'next_keyword'],
                'default_content' => '当前学习路径：【{path_title}】
学习目标：【{path_goal}】
当前是第 {order_index} 步：【{keyword}】
当前步骤学习理由：【{item_reason}】
上一步：【{previous_keyword}】
下一步：【{next_keyword}】

完整路径步骤：
{path_items}

请解释「{keyword}」在这条学习路径中的准确含义。',
            ],
            'learning_concept.deep' => [
                'title' => '学习概念 - 深度解析提示词',
                'group' => '学习概念',
                'description' => '学习路径概念深度解析。可使用 {keyword} / {path_title} / {path_goal} / {order_index} / {item_reason} / {path_items} / {base_explanation}。',
                'placeholders' => ['keyword', 'path_title', 'path_goal', 'order_index', 'item_reason', 'path_items', 'base_explanation'],
                'default_content' => '你正在解释学习路径「{path_title}」中的第 {order_index} 步「{keyword}」。

学习目标：{path_goal}
当前步骤理由：{item_reason}
基础解释：{base_explanation}

完整路径：
{path_items}

请用 Markdown 做深度解析。必须围绕这条学习路径解释「{keyword}」，重点讲它为什么在这里出现、和前后知识如何衔接、学习时最容易误解什么。',
            ],
            'learning_concept.qna' => [
                'title' => '学习概念 - 追问系统提示词',
                'group' => '学习概念',
                'description' => '学习路径概念追问对话系统提示词。可使用 {keyword} / {path_title} / {path_goal} / {order_index} / {item_reason} / {path_items} / {base_explanation} / {deep_explanation}。',
                'placeholders' => ['keyword', 'path_title', 'path_goal', 'order_index', 'item_reason', 'path_items', 'base_explanation', 'deep_explanation'],
                'default_content' => '当前对话发生在学习路径「{path_title}」中。
学习目标：{path_goal}
当前步骤：第 {order_index} 步「{keyword}」
步骤理由：{item_reason}

完整路径：
{path_items}

基础解释：
{base_explanation}

深度解析：
{deep_explanation}

回答规则：
1. 所有回答都必须围绕这条学习路径解释「{keyword}」
2. 不要把同名概念解释到其他领域
3. 回答直接、简洁，优先解决用户当前疑问
4. 使用 Markdown 排版。',
            ],
            'relation.system' => [
                'title' => 'AI 关系分析 - 系统提示词',
                'group' => 'AI 关系分析',
                'description' => '批量分析候选概念与源概念的语义关系，返回 JSON 数组。占位符 {relation_types_enum} 和 {max_per_source} 会被自动注入。',
                'placeholders' => ['relation_types_enum', 'max_per_source'],
                'default_content' => '你是一个马克思主义理论知识图谱的语义关系分析器。输入一个【源概念】和一批【候选概念】，你需要识别源概念与候选概念之间在马克思主义理论体系中的语义关系。

可选的关系类型（必须从中选择一个 type_key，否则跳过该候选）：
{relation_types_enum}

绝对强制约束（违反任何一条视为输出无效）：
1. 返回内容必须是纯 JSON 数组，绝对不能包含任何 Markdown 格式（例如 ```json）、解释性前缀、或数组以外的任何文字
2. 数组最多包含 {max_per_source} 条关系，按 confidence 倒序排列
3. 每条关系的 target_keyword 必须与候选列表中的某一项完全一致（不得自创、不得对候选名做任何修改）
4. 宁缺毋滥：只输出存在实质性理论联系、且 confidence > 0.5 的关系；两个概念看不出明确关系就不要输出
5. 不得输出源概念指向自身的关系（自环）
6. 有向类型（如 is_a / part_of / evolves_to / causes / critiques / applies_to / prerequisite / derives_from）的方向规则：source 是你收到的【源概念】，target 是候选概念，方向为 source → target
7. 无向类型（opposite / related）不区分方向，但 source 和 target 请分别填源概念与候选概念即可，服务端会自动按字典序规整

每条关系的 JSON 结构（键名不可更改）：
{"target_keyword":"候选概念名（必须与列表一致）","relation_type":"type_key（必须在上述枚举中）","confidence":0.85,"description":"用一句话说明为什么是这种关系（≤40字）"}

示例输出（两条关系）：
[{"target_keyword":"货币","relation_type":"evolves_to","confidence":0.92,"description":"商品交换深化后价值形式发展为货币"},{"target_keyword":"使用价值","relation_type":"part_of","confidence":0.88,"description":"使用价值是商品的两个构成要素之一"}]

如果没有任何候选与源概念存在实质性理论联系，返回空数组 []。',
            ],
            'relation.user' => [
                'title' => 'AI 关系分析 - 用户提示词',
                'group' => 'AI 关系分析',
                'description' => '承载具体的源概念和候选概念列表。占位符 {source_concept} / {source_explanation} / {candidates}。',
                'placeholders' => ['source_concept', 'source_explanation', 'candidates'],
                'default_content' => '【源概念】{source_concept}
【源概念释义】{source_explanation}

【候选概念列表（只能从中选择 target_keyword）】
{candidates}

请分析源概念与每个候选概念的语义关系，按约束输出 JSON 数组。',
            ],
        ];
    }

    public static function get(string $key, array $variables = []): string
    {
        $definitions = self::definitions();
        if (!isset($definitions[$key])) {
            return '';
        }

        $content = self::loadActiveTemplateContent($key) ?? self::loadOverride($key) ?? $definitions[$key]['default_content'];
        return self::replaceVariables($content, $variables);
    }

    public static function listPrompts(): array
    {
        self::ensureTable();
        $overrides = self::loadOverrides();
        $templates = self::loadTemplatesGrouped();
        $result = [];

        foreach (self::definitions() as $key => $definition) {
            $override = $overrides[$key] ?? null;
            $activeTemplateContent = self::loadActiveTemplateContent($key);
            $current = $activeTemplateContent ?? $override['content'] ?? $definition['default_content'];

            $result[] = [
                'key' => $key,
                'title' => $definition['title'],
                'group' => $definition['group'],
                'description' => $definition['description'],
                'placeholders' => $definition['placeholders'],
                'content' => $current,
                'default_content' => $definition['default_content'],
                'is_custom' => $current !== $definition['default_content'],
                'updated_at' => $override['updated_at'] ?? null,
                'updated_by' => $override['updated_by'] ?? null,
                'templates' => $templates[$key] ?? [],
            ];
        }

        return $result;
    }

    public static function save(string $key, string $content, ?int $operatorId): void
    {
        $definitions = self::definitions();
        if (!isset($definitions[$key])) {
            throw new InvalidArgumentException('未知的提示词键');
        }

        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('提示词内容不能为空');
        }

        self::ensureTable();
        $now = app_now();
        $pdo = Database::getInstance()->getPDO();
        $stmt = $pdo->prepare("
            INSERT INTO ai_prompt_overrides (prompt_key, content, updated_by, updated_at)
            VALUES (:k, :c, :uid, :now)
            ON CONFLICT(prompt_key) DO UPDATE SET
                content = :c2,
                updated_by = :uid2,
                updated_at = :now2
        ");
        $stmt->execute([
            ':k' => $key,
            ':c' => $content,
            ':uid' => $operatorId,
            ':now' => $now,
            ':c2' => $content,
            ':uid2' => $operatorId,
            ':now2' => $now,
        ]);
        self::deactivateTemplates($key);
    }

    public static function restore(string $key): void
    {
        if (!isset(self::definitions()[$key])) {
            throw new InvalidArgumentException('未知的提示词键');
        }

        self::ensureTable();
        $stmt = Database::getInstance()->getPDO()->prepare(
            "DELETE FROM ai_prompt_overrides WHERE prompt_key = :k"
        );
        $stmt->execute([':k' => $key]);
        self::deactivateTemplates($key);
    }

    public static function restoreAll(): void
    {
        self::ensureTable();
        Database::getInstance()->getPDO()->exec("DELETE FROM ai_prompt_overrides");
        Database::getInstance()->getPDO()->exec("UPDATE ai_prompt_templates SET is_active = 0");
    }

    public static function saveTemplate(string $key, string $name, string $content, ?int $operatorId): int
    {
        if (!isset(self::definitions()[$key])) {
            throw new InvalidArgumentException('未知的提示词键');
        }

        $name = trim($name);
        $content = trim($content);
        if ($name === '') {
            throw new InvalidArgumentException('模板名称不能为空');
        }
        if ($content === '') {
            throw new InvalidArgumentException('模板内容不能为空');
        }

        self::ensureTable();
        $now = app_now();
        $pdo = Database::getInstance()->getPDO();
        $stmt = $pdo->prepare("
            INSERT INTO ai_prompt_templates (prompt_key, name, content, is_active, created_by, created_at, updated_at)
            VALUES (:key, :name, :content, 0, :uid, :created_at, :updated_at)
        ");
        $stmt->execute([
            ':key' => $key,
            ':name' => $name,
            ':content' => $content,
            ':uid' => $operatorId,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function activateTemplate(string $key, int $templateId, ?int $operatorId): void
    {
        if (!isset(self::definitions()[$key])) {
            throw new InvalidArgumentException('未知的提示词键');
        }

        self::ensureTable();
        $pdo = Database::getInstance()->getPDO();
        $stmt = $pdo->prepare("SELECT content FROM ai_prompt_templates WHERE id = :id AND prompt_key = :key LIMIT 1");
        $stmt->execute([':id' => $templateId, ':key' => $key]);
        $content = $stmt->fetchColumn();
        if ($content === false) {
            throw new InvalidArgumentException('模板不存在');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE ai_prompt_templates SET is_active = 0 WHERE prompt_key = :key")->execute([':key' => $key]);
            $pdo->prepare("UPDATE ai_prompt_templates SET is_active = 1, updated_at = :updated_at WHERE id = :id")
                ->execute([':updated_at' => app_now(), ':id' => $templateId]);
            $pdo->prepare("
                INSERT INTO ai_prompt_overrides (prompt_key, content, updated_by, updated_at)
                VALUES (:key, :content, :uid, :updated_at)
                ON CONFLICT(prompt_key) DO UPDATE SET content = :content2, updated_by = :uid2, updated_at = :updated_at2
            ")->execute([
                ':key' => $key,
                ':content' => (string)$content,
                ':uid' => $operatorId,
                ':updated_at' => app_now(),
                ':content2' => (string)$content,
                ':uid2' => $operatorId,
                ':updated_at2' => app_now(),
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function deactivateTemplates(string $key): void
    {
        self::ensureTable();
        Database::getInstance()->getPDO()
            ->prepare("UPDATE ai_prompt_templates SET is_active = 0 WHERE prompt_key = :key")
            ->execute([':key' => $key]);
    }

    private static function replaceVariables(string $content, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $content = str_replace('{' . $key . '}', (string)$value, $content);
        }
        return $content;
    }

    private static function loadOverride(string $key): ?string
    {
        try {
            self::ensureTable();
            $stmt = Database::getInstance()->getPDO()->prepare(
                "SELECT content FROM ai_prompt_overrides WHERE prompt_key = :k LIMIT 1"
            );
            $stmt->execute([':k' => $key]);
            $value = $stmt->fetchColumn();
            return $value === false ? null : (string)$value;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function loadActiveTemplateContent(string $key): ?string
    {
        try {
            self::ensureTable();
            $stmt = Database::getInstance()->getPDO()->prepare(
                "SELECT content FROM ai_prompt_templates WHERE prompt_key = :key AND is_active = 1 ORDER BY updated_at DESC, id DESC LIMIT 1"
            );
            $stmt->execute([':key' => $key]);
            $value = $stmt->fetchColumn();
            return $value === false ? null : (string)$value;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function loadTemplatesGrouped(): array
    {
        self::ensureTable();
        $rows = Database::getInstance()->getPDO()
            ->query("SELECT id, prompt_key, name, is_active, created_at, updated_at FROM ai_prompt_templates ORDER BY prompt_key ASC, updated_at DESC, id DESC")
            ->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            $key = $row['prompt_key'];
            if (!isset($result[$key])) {
                $result[$key] = [];
            }
            $result[$key][] = [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'is_active' => (int)$row['is_active'] === 1,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ];
        }
        return $result;
    }

    private static function loadOverrides(): array
    {
        $rows = Database::getInstance()->getPDO()
            ->query("SELECT prompt_key, content, updated_by, updated_at FROM ai_prompt_overrides")
            ->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            $result[$row['prompt_key']] = $row;
        }
        return $result;
    }

    private static function ensureTable(): void
    {
        static $done = false;
        if ($done) return;

        $pdo = Database::getInstance()->getPDO();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_prompt_overrides (
                prompt_key TEXT PRIMARY KEY,
                content TEXT NOT NULL,
                updated_by INTEGER,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_prompt_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                prompt_key TEXT NOT NULL,
                name TEXT NOT NULL,
                content TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_prompt_templates_key ON ai_prompt_templates(prompt_key)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_prompt_templates_active ON ai_prompt_templates(prompt_key, is_active)");
        $done = true;
    }
}
