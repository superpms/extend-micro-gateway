<?php

namespace pms\extend\microGateway\source;

use pms\extend\microGateway\MicroApp;
use pms\extend\microGateway\MicroAppRegistry;
use pms\extend\microGateway\MicroAppSources;
use pms\helper\microApp\MicroAppProtocol;

/**
 * @property string|null                   $name                                                         包名
 * @property string|null                   $title                                                        微服务显示标题
 * @property string                        $icon                                                         包图标地址
 * @property string|null                   $description                                                  包描述
 * @property string|null                   $remarks                                                      包备注
 * @property string|null                   $version                                                      包版本
 * @property string                        $author                                                       包作者
 * @property array                         $services                                                     微服务服务声明
 * @property array                         $capabilities                                                 微服务能力声明
 * @property bool|null                     $calls_server_gateway                                         是否主动向 server 宿主网关发起独立请求
 * @property array                         $gateway_apis                                                 需要使用的宿主网关接口
 * @property array                         $gateway_events                                               需要上报的宿主事件
 * @property array|null                    $manage                                                       配置项-管理端
 * @property array|null                    $customer                                                     配置项-客户端
 * @property bool                          $system                                                       是否为系统微服务
 * @property bool                          $private                                                      是否为私有微服务(私有微服务不支持更新)
 */
/**
 * 已同步到宿主本地的微服务声明：按微服务清单读取字段与配置文件。
 */
class MicroAppSource extends MicroAppFile
{

    public function __construct(array $info)
    {
        parent::__construct(false);

        $this->name = static::stringOrNull($info['name'] ?? null);
        $this->title = static::stringOrNull($info['title'] ?? null);
        $this->icon = static::stringOrNull($info['icon'] ?? null);
        $this->description = static::stringOrNull($info['description'] ?? null);
        $this->remarks = static::stringOrNull($info['remarks'] ?? null);
        $this->version = static::stringOrNull($info['version'] ?? null);
        $this->author = static::stringOrNull($info['author'] ?? null);
        $this->services = isset($info['services']) && is_array($info['services']) ? $info['services'] : [];
        $this->capabilities = isset($info['capabilities']) && is_array($info['capabilities']) ? $info['capabilities'] : [];
        if (is_bool($info['calls_server_gateway'] ?? null)) {
            $this->calls_server_gateway = $info['calls_server_gateway'];
        }
        $this->gateway_apis = $info['gateway_apis'] ?? [];
        $this->gateway_events = $info['gateway_events'] ?? [];

        $this->manage = null;
        if (array_key_exists('manage', $info)) {
            $manage = $info['manage'];
            if (is_array($manage)) {
                $this->manage = [];
                if (array_key_exists('cfg_sql', $manage)) {
                    $this->manage['cfg_sql'] = static::stringValue($manage['cfg_sql'] ?? '');
                }
                if (array_key_exists('cfg_db', $manage)) {
                    $this->manage['cfg_db'] = static::stringValue($manage['cfg_db'] ?? '');
                }
                if (array_key_exists('cfg_file', $manage)) {
                    $this->manage['cfg_file'] = static::stringValue($manage['cfg_file'] ?? '');
                }
                if (array_key_exists('cfg_pages', $manage)) {
                    $this->manage['cfg_pages'] = static::stringValue($manage['cfg_pages'] ?? '');
                }
            }
        }
        $this->customer = null;
        if (array_key_exists('customer', $info)) {
            $customer = $info['customer'];
            if (is_array($customer)) {
                $this->customer = [];
                if (array_key_exists('cfg_db', $customer)) {
                    $this->customer['cfg_db'] = static::stringValue($customer['cfg_db'] ?? '');
                }
                if (array_key_exists('cfg_pages', $customer)) {
                    $this->customer['cfg_pages'] = static::stringValue($customer['cfg_pages'] ?? '');
                }
            }

        }

        $this->system = static::boolValue($info['system'] ?? false);
        $this->private = static::boolValue($info['private'] ?? false);
    }

    protected static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    protected static function stringValue(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : $default;
    }

    protected static function boolValue(mixed $value): bool
    {
        return is_bool($value) ? $value : false;
    }

    public function getService(?string $key = null): array
    {
        $services = $this->toArray()['services'] ?? [];
        if (!is_array($services)) {
            return [];
        }
        if ($key === null) {
            return $services;
        }
        $service = $services[$key] ?? [];
        return is_array($service) ? $service : [];
    }

    /**
     * 获取微服务能力声明。
     */
    public function getCapabilities(?string $value = null): array
    {
        $capabilities = $this->toArray()['capabilities'] ?? [];
        if (!is_array($capabilities)) {
            return [];
        }
        if ($value === null) {
            return $capabilities;
        }

        $matched = [];
        foreach ($capabilities as $capability) {
            if (is_array($capability) && ($capability['value'] ?? null) === $value) {
                $matched[] = $capability;
            }
        }
        return $matched;
    }


    /**
     * @var MicroAppFile|null 登记文件中宿主为该微服务保存的设置
     */
    protected MicroAppFile|null $extra = null;

    protected function mountExtra(): static
    {
        if ($this->extra === null) {
            $this->extra = (new MicroAppFile())->restore(MicroAppRegistry::extra($this->name));
        }
        return $this;
    }

    public function getExtra(?string $key = null, mixed $default = null): mixed
    {
        $this->mountExtra();
        if ($key === null) {
            return $this->extra;
        }
        return $this->extra[$key] ?? (is_array($default) ? (new MicroAppFile())->restore($default) : $default);
    }

    public function setExtra(string $key, mixed $value): static
    {
        $this->mountExtra();
        $this->extra[$key] = $value;
        return $this;
    }

    public function save(): void
    {
        if ($this->extra !== null) {
            MicroAppRegistry::saveExtra($this->name, $this->extra->toArray());
        }

        if ($this->manage_cfg_file_changed) {
            MicroApp::request($this->name, 'POST', MicroAppProtocol::PATH_CONFIG_FILE, $this->manage_cfg_file);
            $this->manage_cfg_file_changed = false;
        }
    }


    // -----------管理端-数据库结构文件----------- //

    protected string|null $manage_cfg_sql_path = '';

    public function getManageCfgSqlPath(): ?string
    {
        if ($this->manage_cfg_sql_path === '') {
            $this->manage_cfg_sql_path = null;
            $path = $this->manage?->cfg_sql ?? null;
            if (!empty($path)) {
                $path = MicroAppSources::path($this->name, $path);
                if (is_file($path)) {
                    $this->manage_cfg_sql_path = $path;
                }
            }
        }
        return $this->manage_cfg_sql_path;
    }


    // -----------管理端-数据库配置项----------- //
    protected array|null $manage_cfg_db = null;
    protected string|null $manage_cfg_db_path = '';

    public function getManageCfgDbPath(): ?string
    {
        if ($this->manage_cfg_db_path === '') {
            $this->manage_cfg_db_path = null;
            $path = $this->manage?->cfg_db ?? null;
            if (!empty($path)) {
                $path = MicroAppSources::path($this->name, $path);
                if (is_file($path)) {
                    $this->manage_cfg_db_path = $path;
                }
            }
        }
        return $this->manage_cfg_db_path;
    }

    protected function mountManageCfgDb(): static
    {
        if ($this->manage_cfg_db === null) {
            $this->manage_cfg_db = [];
            if ($this->manage !== null) {
                $path = static::getManageCfgDbPath();
                if ($path !== null) {
                    $this->manage_cfg_db = load_json_config($path);
                }
            }
        }
        return $this;
    }

    public function getManageCfgDb()
    {
        return $this->mountManageCfgDb()->manage_cfg_db['data'] ?? [];
    }

    public function getManageCfgDbVersion()
    {
        return $this->mountManageCfgDb()->manage_cfg_db['version'] ?? $this->manage_cfg_db['registry'] ?? null;
    }


    // -----------客户端-数据库配置项----------- //
    protected array|null $customer_cfg_db = null;
    protected string|null $customer_cfg_db_path = '';

    public function getCustomerCfgDbPath(): ?string
    {
        if ($this->customer_cfg_db_path === '') {
            $this->customer_cfg_db_path = null;
            $path = $this->customer?->cfg_db ?? null;
            if (!empty($path)) {
                $path = MicroAppSources::path($this->name, $path);
                if (is_file($path)) {
                    $this->customer_cfg_db_path = $path;
                }
            }
        }
        return $this->customer_cfg_db_path;
    }

    protected function mountCustomerCfgDb(): static
    {
        if ($this->customer_cfg_db === null) {
            $this->customer_cfg_db = [];
            if ($this->customer !== null) {
                $path = static::getCustomerCfgDbPath();
                if ($path !== null) {
                    $this->customer_cfg_db = load_json_config($path);
                }
            }
        }
        return $this;
    }

    public function getCustomerCfgDb()
    {
        return $this->mountCustomerCfgDb()->customer_cfg_db['data'] ?? [];
    }

    public function getCustomerCfgDbVersion()
    {
        return $this->mountCustomerCfgDb()->customer_cfg_db['version'] ?? $this->customer_cfg_db['registry'] ?? null;
    }


    // -----------管理端-管理页面----------- //
    protected array|null $manage_cfg_pages = null;
    protected string|null $manage_cfg_pages_path = '';

    public function getManageCfgPagesPath(): ?string
    {
        if ($this->manage_cfg_pages_path === '') {
            $this->manage_cfg_pages_path = null;
            $path = $this->manage?->cfg_pages ?? null;
            if (!empty($path)) {
                $path = MicroAppSources::path($this->name, $path);
                if (is_file($path)) {
                    $this->manage_cfg_pages_path = $path;
                }
            }
        }
        return $this->manage_cfg_pages_path;
    }

    protected function mountManageCfgPages(): static
    {
        if ($this->manage_cfg_pages === null) {
            $this->manage_cfg_pages = [];
            if ($this->manage !== null) {
                $path = static::getManageCfgPagesPath();
                if ($path !== null) {
                    $this->manage_cfg_pages = load_json_config($path);
                }
            }
        }
        return $this;
    }

    public function getManageCfgPages(): ?array
    {
        return $this->mountManageCfgPages()->manage_cfg_pages;
    }






    // -----------客户端-管理页面----------- //

    protected array|null $customer_cfg_pages = null;
    protected string|null $customer_cfg_pages_path = '';

    public function getCustomerCfgPagesPath(): ?string
    {
        if ($this->customer_cfg_pages_path === '') {
            $this->customer_cfg_pages_path = null;
            $path = $this->customer?->cfg_pages ?? null;
            if (!empty($path)) {
                $path = MicroAppSources::path($this->name, $path);
                if (is_file($path)) {
                    $this->customer_cfg_pages_path = $path;
                }
            }
        }
        return $this->customer_cfg_pages_path;
    }

    protected function mountCustomerCfgPages(): static
    {
        if ($this->customer_cfg_pages === null) {
            $this->customer_cfg_pages = [];
            if ($this->customer !== null) {
                $path = static::getCustomerCfgPagesPath();
                if ($path !== null) {
                    $this->customer_cfg_pages = load_json_config($path);
                }
            }
        }
        return $this;
    }

    public function getCustomerCfgPages(): ?array
    {
        return $this->mountCustomerCfgPages()->customer_cfg_pages;
    }


    // -----------管理端-配置文件：微服务自有，经标准信息接口读写----------- //
    protected array|null $manage_cfg_file = null;

    /** 声明的管理端配置文件路径，未声明时为 null。 */
    public function getManageCfgFilePath(): ?string
    {
        $path = $this->manage?->cfg_file ?? null;
        return empty($path) ? null : $path;
    }

    public function getManageCfgFile(): ?array
    {
        if ($this->manage_cfg_file === null) {
            $this->manage_cfg_file = $this->getManageCfgFilePath() === null
                ? []
                : MicroApp::request($this->name, 'GET', MicroAppProtocol::PATH_CONFIG_FILE);
        }
        return $this->manage_cfg_file;
    }

    public function setManageCfgFile(array $data): static
    {
        $this->getManageCfgFile();
        foreach ($data as $key => $value) {
            if (array_key_exists($key, $this->manage_cfg_file)) {
                $this->manage_cfg_file[$key] = $value;
            }
        }
        $this->manage_cfg_file_changed = true;
        return $this;
    }

    protected bool $manage_cfg_file_changed = false;

}
