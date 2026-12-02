<?php

namespace MLMSoft\components;

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\traits\SignedFrontendLoadingTrait;

abstract class ComponentLoaderBase
{
    use SignedFrontendLoadingTrait;

    /** @var string */
    protected $type;

    public function __construct()
    {
        $this->initFrontend();
        $this->setModuleScripts();
        $this->addScriptParams('localeParams', [
            'locale' => get_locale()
        ]);
        $this->type = $this->getType();
    }

    /**
     * @return string
     */
    protected abstract function getType();

    /**
     * @param string $name
     * @param array $props
     */
    public function showComponent($name, $props = [])
    {
        echo $this->getComponentHtml($name, $props);
    }

    public function getComponentHtml($name, $props = [])
    {
        $this->addSignKey();
        $this->enqueue();
        $propsArray = [];
        foreach ($props as $key => $value) {
            /**
             * Boolean props need real HTML boolean-attribute semantics,
             * not a plain string cast: `(string) false` is '', which used
             * to render as `key=""` — an attribute that IS present, with
             * an empty value. A custom element that checks for the
             * attribute's mere presence (the same convention native
             * boolean attributes like `disabled`/`checked` use) reads
             * that as true regardless of the empty value, so a `false`
             * prop never actually turned anything off.
             *
             * @since 3.38.0 Fixed boolean props always rendering as "on".
             */
            if (false === $value || null === $value) {
                continue;
            }
            if (true === $value) {
                $propsArray[] = $key;
                continue;
            }
            $propsArray[] = $key . '="' . $value . '"';
        }
        $propsString = implode(' ', $propsArray);
        return "<$name $propsString></$name>";
    }

    protected function getPrefix()
    {
        return MLMSoftPlugin::PLUGIN_PREFIX . 'components_' . $this->type;
    }

    protected function getBaseDir()
    {
        return MLMSOFT_V3_PLUGIN_FILE;
    }

    protected function getPathToStyles()
    {
        return 'components/' . $this->type . '/frontend/assets';
    }

    protected function getPathToEntries()
    {
        return 'components/' . $this->type . '/frontend/assets/entry';
    }
}