import{c as e,d as t,h as n,l as r,o as i,p as a,s as o}from"./directive-C0vuPHAp.js";import{i as s,n as c,t as l}from"./tablemakerPkComponents-qIPFZeSr.js";import{b as u,c as d,f,g as p,h as m,l as h,o as g,s as _,v,y}from"./icons-k1pvx6yX-HPOcLa_V.js";import{p as b}from"./animate-with-class-CjTZI0NU-lDlSEpEV.js";var x=customElements;if(!x.__pkSafeDefine){let e=x.define.bind(x);x.define=((t,n,r)=>{x.get(t)||e(t,n,r)}),x.__pkSafeDefine=!0}var S=class extends o{constructor(...e){super(...e),this.icon=``,this.name=``,this.unsubscribeRegistry=null}static{this.styles=n`
        :host {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: none;
            /* Square em box + slight baseline nudge for inline text. Flex
             * parents (e.g. button slots) should zero vertical-align. */
            width: 1em;
            height: 1em;
            line-height: 1;
            vertical-align: -0.125em;
        }

        svg {
            display: block;
            width: 100%;
            height: 100%;
            fill: currentColor;
            /* Allow intentional path overhang past the icon canvas. */
            overflow: visible;
        }
    `}connectedCallback(){super.connectedCallback(),this.unsubscribeRegistry=h(()=>{this.requestUpdate()})}disconnectedCallback(){this.unsubscribeRegistry?.(),this.unsubscribeRegistry=null,super.disconnectedCallback()}render(){let e=_(this.icon||this.name);return e?a`${b(g(e,{title:this.label}))}`:t}};e([i()],S.prototype,`icon`,void 0),e([i()],S.prototype,`name`,void 0),e([i()],S.prototype,`label`,void 0),S=e([r(`pk-icon`)],S),d({check:f,ellipsis:m,gear:p,plus:v,trash:y,xmark:u});var C=[s,c,S],w=!1;async function T(){if(!w){for(let e of C)if(typeof e!=`function`)throw Error(`Table Maker Plugin Kit constructor missing from bundle`);await Promise.all(l.map(e=>customElements.whenDefined(e))),w=!0}}await T();
//# sourceMappingURL=pluginKit-CgKpV2n7.js.map