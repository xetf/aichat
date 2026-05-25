<?php
/**
 * @file ChainSignature.php
 * @brief 链路签名工具：将一条探索链路（chain）映射为稳定签名（sha1）。
 *
 * 设计原则：
 *   - 后端是签名权威。前端**只**传 chain 数组，所有 hash 计算放后端，避免前后端算法漂移导致缓存键裂开。
 *   - chain 包含"到当前节点为止的前序节点序列"，**不含末端 keyword 自身**（与前端 navStack 保持一致）。
 *   - 归一化策略保守：只去除空白与空串，不做去重 / 大小写折叠 / 长度截断，
 *     这样不同链路绝不冲突；后续如需提高复用率（合并同义链路），再迭代。
 *
 * @example
 *   ChainSignature::compute(['商品', '价值', '货币']) → 'sha1:...'
 *   ChainSignature::compute([]) → 与"无链路上下文"对齐的固定签名
 */

class ChainSignature {
    /**
     * 计算链路签名。
     *
     * @param array $chain 前序节点数组（不含末端自身）
     * @return string sha1 签名
     */
    public static function compute(array $chain): string {
        $normalized = self::normalize($chain);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = '[]';
        }
        return sha1($json);
    }

    /**
     * 归一化链路：trim 每一项、丢弃空字符串与非字符串，保留原顺序。
     *
     * @param array $chain
     * @return array
     */
    public static function normalize(array $chain): array {
        $out = [];
        foreach ($chain as $item) {
            if (!is_string($item)) {
                continue;
            }
            $t = trim($item);
            if ($t === '') {
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    /**
     * 解析 HTTP 入参为 chain 数组，兼容三种来源：
     *   - GET ?chain=a,b,c  （逗号分隔字符串）
     *   - POST body.chain = "a,b,c"
     *   - POST body.chain = ["a","b","c"]
     *
     * @param mixed $raw
     * @return array
     */
    public static function fromRequest($raw): array {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_array($raw)) {
            return self::normalize($raw);
        }
        if (is_string($raw)) {
            $parts = explode(',', $raw);
            return self::normalize($parts);
        }
        return [];
    }
}
