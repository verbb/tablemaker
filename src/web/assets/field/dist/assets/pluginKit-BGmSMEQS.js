import{c as e,d as t,h as n,l as r,o as i,p as a,s as o}from"./directive-C0vuPHAp.js";import{i as s,n as c,t as l}from"./tablemakerPkComponents-ByRahHM1.js";import{b as u,c as d,f,g as p,h as m,l as h,o as g,s as _,v,x as y,y as b}from"./icons-k1pvx6yX-CXL6PiG8.js";import{p as x}from"./animate-with-class-CjTZI0NU-BksMy5ew.js";var S=customElements;if(!S.__pkSafeDefine){let e=S.define.bind(S);S.define=((t,n,r)=>{S.get(t)||e(t,n,r)}),S.__pkSafeDefine=!0}var C=class extends o{constructor(...e){super(...e),this.icon=``,this.name=``,this.unsubscribeRegistry=null}static{this.styles=n`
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
    `}connectedCallback(){super.connectedCallback(),this.unsubscribeRegistry=h(()=>{this.requestUpdate()})}disconnectedCallback(){this.unsubscribeRegistry?.(),this.unsubscribeRegistry=null,super.disconnectedCallback()}render(){let e=_(this.icon||this.name);return e?a`${x(g(e,{title:this.label}))}`:t}};e([i()],C.prototype,`icon`,void 0),e([i()],C.prototype,`name`,void 0),e([i()],C.prototype,`label`,void 0),C=e([r(`pk-icon`)],C),d({check:f,ellipsis:m,gear:p,plus:v,table:b,trash:u,xmark:y});var w=[s,c,C],T=!1;async function E(){if(!T){for(let e of w)if(typeof e!=`function`)throw Error(`Table Maker Plugin Kit constructor missing from bundle`);await Promise.all(l.map(e=>customElements.whenDefined(e))),T=!0}}await E();
//# sourceMappingURL=pluginKit-BGmSMEQS.js.map